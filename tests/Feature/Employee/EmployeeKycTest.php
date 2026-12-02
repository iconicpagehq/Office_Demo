<?php

namespace Tests\Feature\Employee;

use App\Models\EmployeeKyc;
use App\Models\EmployeeKycDocument;
use App\Models\User;
use App\Notifications\EmployeeKycNotification;
use App\Rbac\Rbac;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Rbac\RbacTestCase;

/**
 * The employee onboarding KYC module, from both ends of the desk.
 *
 * The assertions that matter here are the ones a UI test cannot make: that a
 * sensitive number never leaves the server in the clear for somebody with no
 * reason to see it, that an upload cannot escape the private disk, and that a
 * correction round sends back one document rather than the whole file.
 */
class EmployeeKycTest extends RbacTestCase
{
    use RefreshDatabase;

    /** Slots only somebody with a previous employer can produce. */
    private const EXPERIENCED_ONLY = ['experience_letter', 'relieving_letter', 'salary_slip', 'other'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRbac();
    }

    private function employee(): User
    {
        return User::factory()->withRbacRole('development')->create()->fresh();
    }

    private function hr(): User
    {
        return User::factory()->withRbacRole('hr')->create()->fresh();
    }

    /**
     * HR Staff may review but not rewrite the checklist; only the HR Manager
     * holds kyc.manage, so a test about the checklist starts from here.
     */
    private function hrManager(): User
    {
        return User::factory()->withRbacRole('hr_manager')->create()->fresh();
    }

    /**
     * Open the checklist the way the employee does, so the record and its
     * document slots exist before a test reaches for them.
     */
    private function openKyc(User $employee): EmployeeKyc
    {
        $this->actingAs($employee)->getJson('/api/my-kyc')->assertSuccessful();

        return EmployeeKyc::where('user_id', $employee->id)->sole();
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function stepData(): array
    {
        return [
            'personal' => [
                'full_name' => 'Dev Sharma',
                'father_name' => 'Ramesh Sharma',
                'mother_name' => 'Sunita Sharma',
                'date_of_birth' => '1995-04-12',
                'gender' => 'Male',
                'marital_status' => 'Married',
                'nationality' => 'Indian',
                'personal_email' => 'dev.personal@example.com',
                'mobile' => '9876543210',
                'alternate_mobile' => '9876500000',
                'employment_type' => 'experienced',
            ],
            'address' => [
                'same_as_permanent' => true,
                'permanent_address' => [
                    'address_line_1' => '12 Shivaji Nagar',
                    'city' => 'Pune',
                    'state' => 'Maharashtra',
                    'country' => 'India',
                    'pin_code' => '411001',
                ],
            ],
            'identity' => [
                'aadhaar_number' => '687654321821',
                'pan_number' => 'ABCDE1234F',
            ],
            'bank' => [
                'account_holder_name' => 'Dev Sharma',
                'bank_name' => 'HDFC Bank',
                'account_number' => '50100123456789',
                'confirm_account_number' => '50100123456789',
                'ifsc_code' => 'HDFC0001234',
                'branch_name' => 'Kothrud',
            ],
            'emergency' => [
                'name' => 'Rita Sharma',
                'relationship' => 'Spouse',
                'phone' => '9812345678',
                'address' => '12 Shivaji Nagar, Pune',
            ],
        ];
    }

    private function saveSteps(User $employee): void
    {
        foreach ($this->stepData() as $step => $payload) {
            $this->actingAs($employee)
                ->putJson('/api/my-kyc/steps/'.$step, $payload)
                ->assertSuccessful();
        }
    }

    /**
     * Step 1 again, only declaring a different employment type.
     */
    private function declareType(User $employee, string $type): void
    {
        $this->actingAs($employee)
            ->putJson('/api/my-kyc/steps/personal', [...$this->stepData()['personal'], 'employment_type' => $type])
            ->assertSuccessful();
    }

    /**
     * @return list<EmployeeKycDocument>
     */
    private function uploadAll(User $employee, EmployeeKyc $kyc): array
    {
        $uploaded = [];

        foreach ($kyc->documents()->where('is_mandatory', true)->get() as $document) {
            $this->uploadDocument($employee, $document);
            $uploaded[] = $document;
        }

        return $uploaded;
    }

    private function uploadDocument(User $employee, EmployeeKycDocument $document, string $name = 'proof.png'): void
    {
        $this->actingAs($employee)
            ->postJson('/api/my-kyc/documents/'.$document->id.'/upload', [
                'file' => UploadedFile::fake()->image($name, 600, 800),
            ])
            ->assertSuccessful();
    }

    /**
     * A submission with every section filled and every mandatory document in.
     *
     * @return array{0: User, 1: EmployeeKyc, 2: User}
     */
    private function submittedKyc(): array
    {
        $employee = $this->employee();
        $this->saveSteps($employee);

        $kyc = EmployeeKyc::where('user_id', $employee->id)->sole();
        $this->uploadAll($employee, $kyc);

        $this->actingAs($employee)->postJson('/api/my-kyc/submit')->assertSuccessful();

        return [$employee, $kyc->fresh(), $this->hr()];
    }

    public function test_first_open_creates_a_record_with_one_slot_per_document_type(): void
    {
        $employee = $this->employee();

        $data = $this->actingAs($employee)->getJson('/api/my-kyc')->assertSuccessful()->json('data');

        $this->assertSame('not_started', $data['record']['status']);
        $this->assertSame(0, $data['record']['completion_percentage']);
        $this->assertCount(11, $data['documents']);
        $this->assertSame(7, $data['stats']['documents_required']);
        $this->assertCount(6, $data['steps']);
        $this->assertSame($employee->name, $data['prefill']['full_name']);
    }

    public function test_admin_accounts_have_no_personal_kyc_of_their_own(): void
    {
        $this->actingAs($this->admin())->getJson('/api/my-kyc')->assertForbidden();
    }

    public function test_saving_a_step_starts_the_record_and_scores_it(): void
    {
        $employee = $this->employee();

        $record = $this->actingAs($employee)
            ->putJson('/api/my-kyc/steps/personal', $this->stepData()['personal'])
            ->assertSuccessful()
            ->json('data.record');

        $this->assertSame('in_progress', $record['status']);
        $this->assertGreaterThan(0, $record['completion_percentage']);
        $this->assertSame('Dev Sharma', $record['personal']['full_name']);
        $this->assertSame('9876543210', $record['personal']['mobile']);
    }

    public function test_a_current_address_is_demanded_once_same_as_permanent_is_off(): void
    {
        $employee = $this->employee();

        $this->actingAs($employee)
            ->putJson('/api/my-kyc/steps/address', [
                'same_as_permanent' => false,
                'permanent_address' => $this->stepData()['address']['permanent_address'],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['current_address.city', 'current_address.pin_code']);

        $this->actingAs($employee)
            ->putJson('/api/my-kyc/steps/address', $this->stepData()['address'])
            ->assertSuccessful();
    }

    public function test_tick_same_as_permanent_copies_the_address(): void
    {
        $employee = $this->employee();

        $data = $this->actingAs($employee)
            ->putJson('/api/my-kyc/steps/address', $this->stepData()['address'])
            ->assertSuccessful()
            ->json('data');

        $this->assertSame('Pune', $data['record']['current_address']['city']);
        $this->assertTrue($data['steps'][1]['complete']);
    }

    public function test_identity_and_bank_numbers_are_checked_against_their_real_shapes(): void
    {
        $employee = $this->employee();

        $this->actingAs($employee)
            ->putJson('/api/my-kyc/steps/identity', ['aadhaar_number' => '123456789012', 'pan_number' => 'ABCDE1234F'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['aadhaar_number']);

        $this->actingAs($employee)
            ->putJson('/api/my-kyc/steps/identity', ['aadhaar_number' => '687654321821', 'pan_number' => 'abcde1234'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['pan_number']);

        $this->actingAs($employee)
            ->putJson('/api/my-kyc/steps/bank', [
                'account_holder_name' => 'Dev Sharma',
                'bank_name' => 'HDFC Bank',
                'account_number' => '50100123456789',
                'confirm_account_number' => '50100123456780',
                'ifsc_code' => 'HDFC0001234',
                'branch_name' => 'Kothrud',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['confirm_account_number']);
    }

    public function test_an_uploaded_document_lands_on_the_private_disk_under_a_generated_name(): void
    {
        Storage::fake('local');

        $employee = $this->employee();
        $document = $this->openKyc($employee)->documents()->where('document_key', 'pan_card')->sole();

        $this->uploadDocument($employee, $document, 'my pan card.png');

        $document->refresh();

        $this->assertSame('uploaded', $document->status);
        $this->assertSame('my pan card.png', $document->original_filename);
        $this->assertStringStartsWith('kyc/'.$employee->id.'/pan_card/', $document->file_path);
        $this->assertStringNotContainsString('pan card', $document->file_path);
        Storage::disk('local')->assertExists($document->file_path);
    }

    public function test_an_executable_is_refused(): void
    {
        Storage::fake('local');

        $employee = $this->employee();
        $document = $this->openKyc($employee)->documents()->where('document_key', 'resume')->sole();

        $this->actingAs($employee)
            ->postJson('/api/my-kyc/documents/'.$document->id.'/upload', [
                'file' => UploadedFile::fake()->create('payload.exe', 12, 'application/x-msdownload'),
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['file']);

        $this->assertNull($document->fresh()->file_path);
        $this->assertSame('not_uploaded', $document->fresh()->status);
    }

    public function test_a_document_cannot_be_uploaded_into_someone_elses_slot(): void
    {
        Storage::fake('local');

        $owner = $this->employee();
        $intruder = $this->employee();

        $document = $this->openKyc($owner)->documents()->first();

        $this->actingAs($intruder)
            ->postJson('/api/my-kyc/documents/'.$document->id.'/upload', [
                'file' => UploadedFile::fake()->image('proof.png'),
            ])
            ->assertForbidden();

        $this->assertNull($document->fresh()->file_path);
    }

    public function test_submission_is_blocked_until_every_upload_is_in(): void
    {
        Storage::fake('local');

        $employee = $this->employee();
        $this->saveSteps($employee);

        $kyc = EmployeeKyc::where('user_id', $employee->id)->sole();

        $this->actingAs($employee)
            ->postJson('/api/my-kyc/submit')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['documents']);

        $this->uploadAll($employee, $kyc);

        $this->actingAs($employee)->postJson('/api/my-kyc/submit')->assertSuccessful();

        $kyc->refresh();

        $this->assertSame('submitted', $kyc->status);
        $this->assertNotNull($kyc->submitted_at);
        $this->assertSame(100, $kyc->completion_percentage);
        $this->assertSame(7, $kyc->documents()->where('status', 'under_review')->count());
    }

    public function test_hr_is_notified_when_a_submission_arrives(): void
    {
        Storage::fake('local');
        Notification::fake();

        $employee = $this->employee();
        $reviewer = $this->hr();

        $this->saveSteps($employee);
        $kyc = EmployeeKyc::where('user_id', $employee->id)->sole();
        $this->uploadAll($employee, $kyc);

        $this->actingAs($employee)->postJson('/api/my-kyc/submit')->assertSuccessful();

        Notification::assertSentTo(
            $reviewer,
            EmployeeKycNotification::class,
            fn (EmployeeKycNotification $notification) => $notification->toArray($reviewer)['type'] === 'kyc_submitted'
        );
    }

    public function test_a_submitted_record_is_locked_for_the_employee_and_masked(): void
    {
        Storage::fake('local');

        [$employee, $kyc] = $this->submittedKyc();

        $record = $this->actingAs($employee)->getJson('/api/my-kyc')->json('data.record');

        $this->assertSame('submitted', $kyc->fresh()->status);
        $this->assertFalse($record['editable']);
        $this->assertNull($record['identity']['aadhaar_number']);
        $this->assertSame('XXXX XXXX 1821', $record['identity']['aadhaar_masked']);
        $this->assertSame('ABCDE****F', $record['identity']['pan_masked']);
        $this->assertNull($record['bank']['account_number']);
        $this->assertSame('XXXXXXXXXX6789', $record['bank']['account_number_masked']);

        $this->actingAs($employee)
            ->putJson('/api/my-kyc/steps/personal', $this->stepData()['personal'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['status']);
    }

    public function test_the_hr_queue_never_carries_a_raw_identity_number(): void
    {
        Storage::fake('local');

        [, $kyc] = $this->submittedKyc();

        $response = $this->actingAs($this->hr())->getJson('/api/admin/kyc')->assertSuccessful();

        $row = collect($response->json('data.records.data'))->firstWhere('id', $kyc->id);

        $this->assertSame('submitted', $row['status']);
        $this->assertNull($row['identity']['aadhaar_number']);
        $this->assertSame('XXXX XXXX 1821', $row['identity']['aadhaar_masked']);
        $this->assertSame('XXXXXXXXXX6789', $row['bank']['account_number_masked']);
        $this->assertSame(0, $row['stats']['documents_action_required']);
        $this->assertSame(7, $row['stats']['documents_pending']);
        $this->assertNotEmpty($row['employee']['name']);

        $body = $response->getContent();

        $this->assertStringNotContainsString('687654321821', $body);
        $this->assertStringNotContainsString('50100123456789', $body);
        $this->assertStringNotContainsString('ABCDE1234F', $body);
    }

    public function test_only_a_verifier_sees_the_numbers_and_the_file_bytes(): void
    {
        Storage::fake('local');

        [$employee, $kyc] = $this->submittedKyc();

        // Another employee holds no KYC console permission at all.
        $this->actingAs($this->employee())->getJson('/api/admin/kyc/'.$kyc->id)->assertForbidden();

        $reviewer = $this->hr();
        $data = $this->actingAs($reviewer)->getJson('/api/admin/kyc/'.$kyc->id)->assertSuccessful()->json('data');

        $this->assertSame('687654321821', $data['record']['identity']['aadhaar_number']);
        $this->assertSame('ABCDE1234F', $data['record']['identity']['pan_number']);
        $this->assertSame('50100123456789', $data['record']['bank']['account_number']);
        $this->assertTrue($data['abilities']['verify']);
        $this->assertFalse($data['ready_to_verify'], 'no document has been signed off yet');
        $this->assertNotEmpty($data['history']);

        $document = $kyc->documents()->where('status', 'under_review')->first();

        $this->actingAs($reviewer)
            ->getJson('/api/admin/kyc/documents/'.$document->id.'/download')
            ->assertSuccessful();

        // The employee may still read their own file back.
        $this->actingAs($employee)
            ->getJson('/api/my-kyc/documents/'.$document->id.'/download')
            ->assertSuccessful();
    }

    public function test_a_rejected_document_needs_only_itself_replaced(): void
    {
        Storage::fake('local');

        [$employee, $kyc, $reviewer] = $this->submittedKyc();

        $pan = $kyc->documents()->where('document_key', 'pan_card')->sole();
        $aadhaar = $kyc->documents()->where('document_key', 'aadhaar_card')->sole();

        // A return without a reason tells the employee nothing, so it is refused.
        $this->actingAs($reviewer)
            ->postJson('/api/admin/kyc/documents/'.$pan->id.'/review', ['decision' => 'reject'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['remarks']);

        $this->actingAs($reviewer)
            ->postJson('/api/admin/kyc/documents/'.$pan->id.'/review', [
                'decision' => 'reject',
                'remarks' => 'The PAN image is blurred.',
            ])
            ->assertSuccessful();

        $this->assertSame('rejected', $pan->fresh()->status);
        $this->assertSame('under_review', $aadhaar->fresh()->status, 'the other slot is untouched');
        $this->assertSame('under_review', $kyc->fresh()->status);

        $this->actingAs($reviewer)
            ->postJson('/api/admin/kyc/'.$kyc->id.'/decision', [
                'decision' => 'request_correction',
                'remarks' => 'Only the PAN card needs replacing.',
                'document_ids' => [$pan->id],
            ])
            ->assertSuccessful();

        $kyc->refresh();

        $this->assertSame('action_required', $kyc->status);
        $this->assertTrue($kyc->isEditable());
        $this->assertSame('replacement_required', $pan->fresh()->status);
        $this->assertSame('Only the PAN card needs replacing.', $pan->fresh()->hr_remarks);
        $this->assertSame('under_review', $aadhaar->fresh()->status);

        // Resubmitting without replacing the returned copy would achieve nothing.
        $this->actingAs($employee)->postJson('/api/my-kyc/submit')->assertStatus(422);

        $this->uploadDocument($employee, $pan->fresh(), 'pan_clear.png');

        $this->assertSame('uploaded', $pan->fresh()->status);
        $this->assertNull($pan->fresh()->hr_remarks);

        $this->actingAs($employee)->postJson('/api/my-kyc/submit')->assertSuccessful();

        $this->assertSame('resubmitted', $kyc->fresh()->status);
        $this->assertSame('under_review', $pan->fresh()->status);
        // Nothing that was already in place got thrown away on the way back.
        $this->assertSame(0, $kyc->documents()->where('is_mandatory', true)->where('status', 'not_uploaded')->count());
    }

    public function test_a_record_can_only_be_verified_once_every_mandatory_document_is_signed_off(): void
    {
        Storage::fake('local');

        [$employee, $kyc, $reviewer] = $this->submittedKyc();

        $this->actingAs($reviewer)
            ->postJson('/api/admin/kyc/'.$kyc->id.'/decision', ['decision' => 'start_review'])
            ->assertSuccessful();

        $this->assertSame('under_review', $kyc->fresh()->status);

        $this->actingAs($reviewer)
            ->postJson('/api/admin/kyc/'.$kyc->id.'/decision', ['decision' => 'approve'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['documents']);

        foreach ($kyc->documents()->where('is_mandatory', true)->get() as $document) {
            $this->actingAs($reviewer)
                ->postJson('/api/admin/kyc/documents/'.$document->id.'/review', ['decision' => 'verify'])
                ->assertSuccessful();
        }

        $this->actingAs($reviewer)
            ->postJson('/api/admin/kyc/'.$kyc->id.'/decision', [
                'decision' => 'approve',
                'remarks' => 'All documents match the employee records.',
            ])
            ->assertSuccessful();

        $kyc->refresh();

        $this->assertSame('verified', $kyc->status);
        $this->assertNotNull($kyc->verified_at);
        $this->assertSame($reviewer->id, $kyc->reviewer_id);
        $this->assertFalse($kyc->isEditable());
        $this->assertSame(7, $kyc->documents()->where('status', 'verified')->count());

        // A verified record is closed: the employee cannot rewrite it any more.
        $this->actingAs($employee)
            ->putJson('/api/my-kyc/steps/bank', $this->stepData()['bank'])
            ->assertStatus(422);
    }

    public function test_a_correction_round_leaves_verified_documents_verified(): void
    {
        Storage::fake('local');

        [$employee, $kyc, $reviewer] = $this->submittedKyc();

        $documents = $kyc->documents()->where('is_mandatory', true)->get();
        $aadhaar = $documents->firstWhere('document_key', 'aadhaar_card');
        $pan = $documents->firstWhere('document_key', 'pan_card');

        $this->actingAs($reviewer)
            ->postJson('/api/admin/kyc/documents/'.$aadhaar->id.'/review', ['decision' => 'verify'])
            ->assertSuccessful();

        $this->actingAs($reviewer)
            ->postJson('/api/admin/kyc/'.$kyc->id.'/decision', [
                'decision' => 'request_correction',
                'remarks' => 'PAN still needs a clear copy.',
                'document_ids' => [$pan->id],
            ])
            ->assertSuccessful();

        $this->assertSame('verified', $aadhaar->fresh()->status, 'a signed-off document is never re-asked for');
        $this->assertSame('replacement_required', $pan->fresh()->status);

        $this->uploadDocument($employee, $pan->fresh(), 'pan_clear.png');
        $this->uploadDocument($employee, $aadhaar->fresh(), 'aadhaar_copy.png');

        // Both files were in hand before, and both are still the slots they belong to.
        $this->assertSame('uploaded', $aadhaar->fresh()->status);
        $this->assertNotNull($aadhaar->fresh()->uploaded_at);
    }

    public function test_a_verified_document_cannot_be_removed_by_the_employee(): void
    {
        Storage::fake('local');

        [$employee, $kyc, $reviewer] = $this->submittedKyc();

        $aadhaar = $kyc->documents()->where('document_key', 'aadhaar_card')->sole();
        $pan = $kyc->documents()->where('document_key', 'pan_card')->sole();

        $this->actingAs($reviewer)
            ->postJson('/api/admin/kyc/documents/'.$aadhaar->id.'/review', ['decision' => 'verify'])
            ->assertSuccessful();

        $this->actingAs($reviewer)
            ->postJson('/api/admin/kyc/'.$kyc->id.'/decision', [
                'decision' => 'request_correction',
                'remarks' => 'Replace the PAN only.',
                'document_ids' => [$pan->id],
            ])
            ->assertSuccessful();

        $this->actingAs($employee)
            ->deleteJson('/api/my-kyc/documents/'.$aadhaar->id)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['document']);

        $this->assertNotNull($aadhaar->fresh()->file_path);

        $this->actingAs($employee)
            ->deleteJson('/api/my-kyc/documents/'.$pan->id)
            ->assertSuccessful();

        $pan->refresh();

        $this->assertNull($pan->file_path);
        $this->assertSame('not_uploaded', $pan->status);
        $this->assertNull($pan->hr_remarks);
    }

    public function test_every_transition_leaves_an_audit_row(): void
    {
        Storage::fake('local');

        [, $kyc, $reviewer] = $this->submittedKyc();

        $pan = $kyc->documents()->where('document_key', 'pan_card')->sole();

        $this->actingAs($reviewer)
            ->postJson('/api/admin/kyc/documents/'.$pan->id.'/review', [
                'decision' => 'request_replacement',
                'remarks' => 'Upload the front side as well.',
            ])
            ->assertSuccessful();

        $actions = $kyc->logs()->pluck('action');

        foreach (['started', 'step_saved', 'document_uploaded', 'submitted', 'document_submitted', 'under_review', 'document_replacement_requested'] as $action) {
            $this->assertTrue($actions->contains($action), "missing audit action: {$action}");
        }

        $log = $kyc->logs()->where('action', 'document_replacement_requested')->sole();

        $this->assertSame($reviewer->id, $log->actor_id);
        $this->assertSame('under_review', $log->previous_status);
        $this->assertSame('replacement_required', $log->new_status);
        $this->assertSame($pan->id, $log->employee_kyc_document_id);
        $this->assertSame('Upload the front side as well.', $log->remarks);
    }

    public function test_an_employee_cannot_review_or_read_the_hr_console(): void
    {
        Storage::fake('local');

        [, $kyc] = $this->submittedKyc();
        $employee = $this->employee();

        $this->actingAs($employee)->getJson('/api/admin/kyc')->assertForbidden();
        $this->actingAs($employee)->getJson('/api/admin/kyc/'.$kyc->id)->assertForbidden();

        $document = EmployeeKycDocument::where('employee_kyc_id', $kyc->id)->first();

        $this->actingAs($employee)
            ->postJson('/api/admin/kyc/documents/'.$document->id.'/review', ['decision' => 'verify'])
            ->assertForbidden();

        $this->actingAs($employee)
            ->getJson('/api/admin/kyc/documents/'.$document->id.'/download')
            ->assertForbidden();

        $this->actingAs($employee)
            ->putJson('/api/admin/kyc/documents/resume/config', ['is_mandatory' => false])
            ->assertForbidden();
    }

    public function test_hr_can_make_an_optional_document_mandatory(): void
    {
        Storage::fake('local');

        $manager = $this->hrManager();

        // HR Staff reviews submissions but does not decide the checklist.
        $this->actingAs($this->hr())
            ->putJson('/api/admin/kyc/documents/experience_letter/config', ['is_mandatory' => true])
            ->assertForbidden();

        $this->actingAs($manager)
            ->putJson('/api/admin/kyc/documents/experience_letter/config', ['is_mandatory' => true])
            ->assertSuccessful();

        $employee = $this->employee();
        $this->openKyc($employee);

        $data = $this->actingAs($employee)->getJson('/api/my-kyc')->json('data');

        $this->assertSame(8, $data['stats']['documents_required']);

        $this->assertTrue((bool) EmployeeKyc::where('user_id', $employee->id)
            ->sole()
            ->documents()
            ->where('document_key', 'experience_letter')
            ->value('is_mandatory'));
    }

    public function test_switching_off_a_document_type_takes_it_off_the_checklist(): void
    {
        Storage::fake('local');

        $this->actingAs($this->admin())
            ->putJson('/api/admin/kyc/documents/photograph/config', ['is_active' => false])
            ->assertSuccessful();

        $data = $this->actingAs($this->employee())->getJson('/api/my-kyc')->assertSuccessful()->json('data');

        $this->assertEmpty(array_filter($data['documents'], fn (array $document) => $document['key'] === 'photograph'));
        $this->assertSame(6, $data['stats']['documents_required']);
    }

    public function test_the_employment_type_is_asked_for_in_the_personal_step(): void
    {
        $employee = $this->employee();

        $payload = $this->stepData()['personal'];
        unset($payload['employment_type']);

        $this->actingAs($employee)
            ->putJson('/api/my-kyc/steps/personal', $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors('employment_type');
    }

    public function test_an_intern_designation_prefills_the_declaration(): void
    {
        $intern = $this->employee();
        $intern->forceFill(['designation' => 'Intern'])->save();

        $this->assertSame('intern', $this->actingAs($intern)->getJson('/api/my-kyc')->json('data.prefill.employment_type'));

        $developer = $this->employee();

        $this->assertSame('', $this->actingAs($developer)->getJson('/api/my-kyc')->json('data.prefill.employment_type'));
    }

    public function test_an_intern_or_fresher_is_never_asked_for_previous_employment_documents(): void
    {
        Storage::fake('local');

        $employee = $this->employee();
        $this->saveSteps($employee);

        // Declared as experienced, every slot is on the list.
        $this->assertCount(11, $this->actingAs($employee)->getJson('/api/my-kyc')->json('data.documents'));

        foreach (['intern', 'fresher'] as $type) {
            $this->declareType($employee, $type);

            $data = $this->actingAs($employee)->getJson('/api/my-kyc')->json('data');

            foreach (self::EXPERIENCED_ONLY as $key) {
                $this->assertNotContains($key, array_column($data['documents'], 'key'));
            }

            // Only the questions nobody can answer were removed. The mandatory
            // core an experienced hire faces is the same core an intern faces.
            $this->assertSame(7, $data['stats']['documents_required']);
            $this->assertCount(4, $data['skipped_documents']);
        }
    }

    public function test_a_document_that_does_not_apply_cannot_be_uploaded(): void
    {
        Storage::fake('local');

        $employee = $this->employee();
        $this->saveSteps($employee);
        $this->declareType($employee, 'intern');

        $kyc = EmployeeKyc::where('user_id', $employee->id)->sole();
        $document = $kyc->documents()->where('document_key', 'salary_slip')->sole();

        // The card is gone from their checklist, so this only arrives as a
        // hand-made request — which is still a request for a document we do not want.
        $this->actingAs($employee)
            ->postJson('/api/my-kyc/documents/'.$document->id.'/upload', [
                'file' => UploadedFile::fake()->image('slip.png'),
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('document');

        $this->assertNull($document->fresh()->file_path);
    }

    public function test_a_file_uploaded_before_the_declaration_stays_on_record_but_off_the_checklist(): void
    {
        Storage::fake('local');

        $employee = $this->employee();
        $kyc = $this->openKyc($employee);
        $document = $kyc->documents()->where('document_key', 'relieving_letter')->sole();
        $this->uploadDocument($employee, $document, 'relieving.png');

        $this->declareType($employee, 'fresher');

        $data = $this->actingAs($employee)->getJson('/api/my-kyc')->json('data');

        $this->assertEmpty(array_filter($data['documents'], fn (array $entry) => $entry['key'] === 'relieving_letter'));
        $this->assertSame(0, $data['stats']['documents_uploaded']);

        // Nothing is deleted: what an employee once filed stays retrievable.
        $this->assertNotNull($document->fresh()->file_path);
    }

    public function test_an_intern_submits_a_complete_kyc_without_the_experienced_documents(): void
    {
        Storage::fake('local');
        Notification::fake();

        $employee = $this->employee();
        $this->saveSteps($employee);
        $this->declareType($employee, 'intern');

        $kyc = EmployeeKyc::where('user_id', $employee->id)->sole();
        $this->uploadAll($employee, $kyc);

        $data = $this->actingAs($employee)->postJson('/api/my-kyc/submit')->assertSuccessful()->json('data');

        $this->assertSame('submitted', $data['record']['status']);
        $this->assertSame(100, $data['record']['completion_percentage']);
        $this->assertCount(7, $data['documents']);

        // HR reads the same shortened list, with the reason printed beside it.
        $review = $this->actingAs($this->hr())
            ->getJson('/api/admin/kyc/'.$kyc->id)
            ->assertSuccessful()
            ->json('data');

        $this->assertCount(7, $review['documents']);
        $this->assertSame('Intern', $review['record']['employment_type_label']);
        $this->assertContains('Salary Slip', $review['skipped_documents']);
        $this->assertFalse($review['ready_to_verify']);
    }

    public function test_the_checklist_tells_hr_which_documents_are_for_experienced_hires_only(): void
    {
        $data = $this->actingAs($this->hrManager())
            ->getJson('/api/admin/kyc/documents/config')
            ->assertSuccessful()
            ->json('data');

        $rows = array_column($data['documents'], null, 'document_key');

        foreach (self::EXPERIENCED_ONLY as $key) {
            $this->assertSame(['experienced'], $rows[$key]['applies_to']);
        }

        $this->assertNull($rows['aadhaar_card']['applies_to']);
        $this->assertSame('Intern', collect($data['employment_types'])->firstWhere('value', 'intern')['label']);
    }

    public function test_an_unknown_step_and_the_upload_step_are_refused(): void
    {
        $employee = $this->employee();

        $this->actingAs($employee)->putJson('/api/my-kyc/steps/salary', ['x' => 1])->assertNotFound();
        $this->actingAs($employee)->putJson('/api/my-kyc/steps/documents', [])->assertStatus(405);
    }

    public function test_the_dashboard_card_reports_progress_without_leaking_anything(): void
    {
        Storage::fake('local');

        [$employee] = $this->submittedKyc();

        $data = $this->actingAs($employee)->getJson('/api/my-kyc/summary')->assertSuccessful()->json('data');

        $this->assertSame('submitted', $data['status']);
        $this->assertSame(7, $data['documents_required']);
        $this->assertSame('View KYC', $data['action']);
        $this->assertArrayNotHasKey('identity', $data);
        $this->assertArrayNotHasKey('bank', $data);
        $this->assertArrayNotHasKey('personal', $data);

        $this->assertNull($this->actingAs($this->admin())->getJson('/api/my-kyc/summary')->json('data'));
    }

    public function test_the_module_permissions_exist_in_the_rbac_matrix(): void
    {
        $this->assertSame(['view', 'submit'], Rbac::MODULE_ACTIONS['my_kyc'] ?? null);
        $this->assertSame(['view', 'verify', 'manage'], Rbac::MODULE_ACTIONS['kyc'] ?? null);
        $this->assertContains('my_kyc.view', Rbac::permissions());
        $this->assertContains('kyc.verify', Rbac::permissions());
        $this->assertContains('kyc.manage', Rbac::permissions());
    }
}
