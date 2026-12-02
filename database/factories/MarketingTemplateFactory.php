<?php

namespace Database\Factories;

use App\Models\MarketingTemplate;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\MarketingTemplate>
 */
class MarketingTemplateFactory extends Factory
{
    protected $model = MarketingTemplate::class;

    public function definition(): array
    {
        return [
            'name' => fake()->unique()->words(3, true),
            'description' => fake()->sentence(),
            'subject' => 'Following up, {{first_name}}',
            'html_body' => '<p>Hi {{name}},</p><p>Thanks for your interest in {{company}}.</p>',
            'followup_type' => null,
            'followup_event' => null,
            'is_active' => true,
            'created_by' => null,
        ];
    }

    public function forEvent(string $event): static
    {
        return $this->state(fn () => ['followup_event' => $event]);
    }

    public function inactive(): static
    {
        return $this->state(fn () => ['is_active' => false]);
    }
}
