<?php

namespace App\Services;

use RuntimeException;

/**
 * Every AI job in the app, on top of GeminiClient (D36).
 *
 * It writes text and nothing else: no tool calls, no sends, no database writes.
 * A human still presses Post Note / Save template / Save segment, and segment
 * rules it proposes are handed to MarketingSegmentRuleValidator exactly like
 * rules a person typed.
 */
class GeminiAssistantService
{
    /** Words per body length the editor offers. */
    private const LENGTHS = [
        'short' => '60 to 90 words',
        'standard' => '90 to 160 words',
        'long' => '160 to 240 words',
    ];

    public function __construct(private readonly GeminiClient $client)
    {
    }

    /**
     * Rewrite a rough draft into a clean, professional CRM note.
     */
    public function note(string $draft): string
    {
        $text = trim($this->client->complete($this->notePrompt($draft)), " \t\n\r\0\x0B\"'`*");

        if ($text === '') {
            throw new RuntimeException('The AI service returned an empty rewrite. Please try again.');
        }

        return mb_substr($text, 0, 5000);
    }

    /**
     * Write a whole template from a one-line brief, optionally for an audience.
     *
     * @return array{subject: string, subjects: list<string>, html_body: string}
     */
    public function templateDraft(string $brief, string $tone = 'professional', string $length = 'standard', string $audience = ''): array
    {
        return $this->decodeTemplate(
            $this->client->complete($this->draftPrompt($brief, $tone, $length, $audience), true, 0.6)
        );
    }

    /**
     * Polish an existing subject and body without changing what they say.
     *
     * @return array{subject: string, subjects: list<string>, html_body: string}
     */
    public function templateImprove(string $subject, string $htmlBody, string $length = 'standard', string $audience = ''): array
    {
        return $this->decodeTemplate(
            $this->client->complete($this->improvePrompt($subject, $htmlBody, $length, $audience), true, 0.4)
        );
    }

    /**
     * Subject lines only — the raw material for an A/B split later (D32).
     *
     * @return list<string>
     */
    public function subjectOptions(string $idea, string $currentSubject = '', int $count = 3): array
    {
        $raw = $this->client->complete($this->subjectPrompt($idea, $currentSubject, $count), true, 0.9);
        $data = json_decode($this->unfence($raw), true);
        $options = is_array($data) ? ($data['subjects'] ?? $data) : [];

        if (! is_array($options)) {
            throw new RuntimeException('The AI service sent back something unreadable. Please try again.');
        }

        $subjects = collect($options)
            ->filter(fn ($option) => is_string($option) && trim($option) !== '')
            ->map(fn ($option) => mb_substr(trim($option), 0, 255))
            ->unique()
            ->take(max(1, min($count, 5)))
            ->values()
            ->all();

        if ($subjects === []) {
            throw new RuntimeException('The AI service did not return any subject lines. Please try again.');
        }

        return $subjects;
    }

    /**
     * Turn a plain-English request into segment rules.
     *
     * Deliberately unvalidated here: the caller runs the same
     * MarketingSegmentRuleValidator a hand-built segment goes through, so an
     * invented field name dies exactly where a typed one would.
     *
     * @param  list<array<string, mixed>>  $catalogue  from MarketingSegmentRuleValidator::catalogue()
     * @return array{groups: array<mixed>, clarification: string|null}
     */
    public function segmentRules(string $plainLanguage, array $catalogue): array
    {
        $raw = $this->client->complete($this->rulesPrompt($plainLanguage, $catalogue), true, 0.1);
        $data = json_decode($this->unfence($raw), true);

        if (! is_array($data) || ! array_key_exists('groups', $data) || ! is_array($data['groups'])) {
            throw new RuntimeException('The AI service did not return usable rules. Please rephrase and try again.');
        }

        $clarification = trim((string) ($data['clarification'] ?? ''));

        return [
            'groups' => $data['groups'],
            'clarification' => $clarification === '' ? null : mb_substr($clarification, 0, 400),
        ];
    }

    // ---------------------------------------------------------------- decoding

    /**
     * @return array{subject: string, subjects: list<string>, html_body: string}
     */
    private function decodeTemplate(string $raw): array
    {
        $data = json_decode($this->unfence($raw), true);

        if (! is_array($data)) {
            throw new RuntimeException('The AI service sent back something unreadable. Please try again.');
        }

        $subject = trim((string) ($data['subject'] ?? ''));

        $subjects = collect($data['subject_options'] ?? [])
            ->filter(fn ($option) => is_string($option) && trim($option) !== '')
            ->map(fn ($option) => mb_substr(trim($option), 0, 255))
            ->unique()
            ->values()
            ->all();

        if ($subject === '' && $subjects !== []) {
            $subject = array_shift($subjects);
        }

        if ($subject === '' || trim((string) ($data['html_body'] ?? '')) === '') {
            throw new RuntimeException('The AI service did not return a usable draft. Please try again.');
        }

        return [
            'subject' => mb_substr($subject, 0, 255),
            'subjects' => collect([$subject])->merge($subjects)->take(3)->values()->all(),
            'html_body' => mb_substr(trim((string) $data['html_body']), 0, 100000),
        ];
    }

    private function unfence(string $raw): string
    {
        return trim((string) preg_replace('/^```(?:json)?\s*|\s*```$/i', '', trim($raw)));
    }

    // ----------------------------------------------------------------- prompts

    private function notePrompt(string $draft): string
    {
        $draft = trim($draft);

        return <<< TXT
            You write notes for a sales CRM. Colleagues read them to understand a lead's history in one pass.

            Rewrite the draft below into correct, simple, professional English.

            Rules:
            - The draft is often Hinglish (Hindi written in English letters), shorthand or broken grammar. Translate it into plain English.
            - Keep every fact: names, phone numbers, amounts, dates, times, areas, objections, promises. Never add details and never drop any.
            - Return one note only. No options, no alternatives, no headings, no bullet points, no markdown, no quotation marks, no "Here is...".
            - One to three short sentences. Third person. Past tense for what happened, future tense for the next step.
            - Use normal CRM words: client, called, not reachable, interested, budget, site visit, follow-up, closing.
            - Output only the rewritten note text.

            Draft:
            {$draft}
            TXT;
    }

    private function draftPrompt(string $brief, string $tone, string $length, string $audience): string
    {
        $brief = trim($brief);
        $tone = trim($tone) ?: 'professional';
        $words = $this->words($length);

        return <<< TXT
            You write marketing email templates for an Indian real-estate sales team. A manager reviews every draft in the
            template editor before it is ever mailed, and one template goes out to hundreds of leads at once.

            Write a new template for this brief.
            Brief: {$brief}
            Tone: {$tone}
            Length: {$words}

            TXT . $this->audienceLine($audience) . $this->outputRules() . "\n" . $this->templateRules($length);
    }

    private function improvePrompt(string $subject, string $htmlBody, string $length, string $audience): string
    {
        $subject = trim($subject) !== '' ? trim($subject) : '(none yet)';
        $htmlBody = trim($htmlBody);

        return <<< TXT
            You write marketing email templates for an Indian real-estate sales team. A manager reviews every draft in the
            template editor before it is ever mailed, and one template goes out to hundreds of leads at once.

            Improve the existing draft below: same purpose, same merge tags, same meaning, but clearer, shorter and easier to
            act on. Add no new facts, offers, dates or prices.
            Length: {$this->words($length)}

            Current subject: {$subject}

            Current body HTML:
            {$htmlBody}

            TXT . $this->audienceLine($audience) . $this->outputRules() . "\n" . $this->templateRules($length);
    }

    private function subjectPrompt(string $idea, string $currentSubject, int $count): string
    {
        $idea = trim($idea) !== '' ? trim($idea) : '(not given)';
        $currentSubject = trim($currentSubject) !== '' ? trim($currentSubject) : '(none yet)';

        return <<< TXT
            You write subject lines for lead emails from an Indian real-estate sales team.

            What the mail is about: {$idea}
            Subject in use now: {$currentSubject}

            Give {$count} subject lines that are clearly different from each other in angle (benefit, urgency, question,
            personal note). Rules:
            - Plain text, under 60 characters each, merge tags such as {{first_name}} allowed.
            - Specific and honest. No ALL CAPS, no emoji, no stacked punctuation, no spam wording ("free", "guaranteed", "act now").
            - Each line must make sense on its own and promise only what the mail can deliver.

            Return a JSON object with one key, "subjects", holding the list of lines. Output only the JSON.
            TXT;
    }

    /**
     * @param  list<array<string, mixed>>  $catalogue
     */
    private function rulesPrompt(string $plainLanguage, array $catalogue): string
    {
        $plainLanguage = trim($plainLanguage);
        $maxRules = (int) config('marketing.segment_max_rules', 20);

        $lines = collect($catalogue)->map(function (array $field): string {
            $line = '- '.$field['field'].' ('.$field['label'].') | operators: '.implode(', ', $field['operators']);

            $values = array_keys((array) ($field['options'] ?? []));

            if ($values !== []) {
                $line .= ' | allowed values: '.implode(', ', $values);
            }

            return $line;
        })->implode("\n");

        return <<< TXT
            You translate a salesperson's plain-English request into rules for a lead-segment builder.

            Request: "{$plainLanguage}"

            Allowed fields and operators (invent nothing else):
            {$lines}

            Value shapes, by the field's control:
            - enum / source / user / template: for "in"/"not_in" give a JSON array, for "eq"/"neq" a single value.
            - bool: true or false.
            - days: a whole number of days.
            - status_days (status_changed_to_within): an object {"status": "...", "days": N}.
            - date "between": an array of two dates as YYYY-MM-DD; "before"/"after": one date as YYYY-MM-DD.

            Rules:
            - groups is a list of OR groups; every rule inside one group must match (AND).
            - At most {$maxRules} rules in total, at most 2 groups.
            - Every field name and operator must come from the list above. Never guess a column.
            - If a phrase has no matching field, leave it out rather than inventing a field. If nothing can be expressed,
              return empty groups and put one short sentence in "clarification" telling the user what could not be expressed.

            Return a JSON object with exactly two keys: "groups" and "clarification" (empty string when not needed).
            Output only the JSON.
            TXT;
    }

    private function audienceLine(string $audience): string
    {
        $audience = trim($audience);

        return $audience === ''
            ? ''
            : "Audience these leads belong to: {$audience}\n"
                ."Write for that audience specifically: speak to why they are in it without naming the filter or the CRM.\n\n";
    }

    private function words(string $length): string
    {
        return self::LENGTHS[$length] ?? self::LENGTHS['standard'];
    }

    private function outputRules(): string
    {
        return <<< TXT
            Return one JSON object with exactly these keys:
            - "subject": the best subject line, plain text, under 60 characters, merge tags allowed.
            - "subject_options": two more subject lines worth offering instead, same rules.
            - "html_body": the email body as an HTML fragment.
            TXT;
    }

    private function templateRules(string $length): string
    {
        $mergeTags = implode(', ', array_map(
            fn (string $tag): string => '{{'.$tag.'}}',
            (array) config('marketing.merge_tags', [])
        ));

        $htmlTags = implode(', ', (array) config('marketing.allowed_tags', []));

        return <<< TXT
            Body rules:
            - {$this->words($length)}: greeting, one or two short paragraphs, one clear call to action, sign-off.
            - Personalise through merge tags, never a hard-coded name. Usable merge tags, written exactly like this: {$mergeTags}
            - A merge tag whose value may be empty must sit inside a sentence that still reads when it is blank.
            - Allowed HTML tags only: {$htmlTags}. Inline style="..." is fine. No <style>, no <script>, no images, no forms,
              no <html>, <head> or <body> wrapper.
            - Do not write an unsubscribe link or a footer; the app appends them to every mail.
            - Plain professional English a first-time reader understands. No ALL CAPS, no stacked exclamation marks, and avoid
              spam-trigger wording such as "free", "guaranteed", "risk-free" or "act now".
            - Output only the JSON object, with no commentary around it.
            TXT;
    }
}
