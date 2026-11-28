<?php

namespace Tests\Feature;

use App\Mail\RequestStatusUpdated;
use App\Models\Department;
use App\Models\Faculty;
use App\Models\Notification;
use App\Models\Programme;
use App\Models\Request as DocumentRequest;
use App\Models\RequestType;
use App\Models\User;
use App\Services\ReceiptDocument;
use App\Services\RequestStatusNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class ReceiptNotificationTest extends TestCase
{
    use RefreshDatabase;

    private User $student;

    private Department $pickupOffice;

    private DocumentRequest $request;

    protected function setUp(): void
    {
        parent::setUp();

        $faculty = Faculty::create(['name' => 'Faculty of Engineering', 'code' => 'FE', 'matricule_prefix' => 'FE']);
        $department = Department::create([
            'faculty_id' => $faculty->id,
            'name' => 'Computer Engineering',
            'code' => 'CE',
            'type' => 'academic',
        ]);
        $this->pickupOffice = Department::create([
            'faculty_id' => $faculty->id,
            'name' => 'Transcripts & Records',
            'code' => 'TRD',
            'type' => 'admin',
        ]);
        $programme = Programme::create([
            'department_id' => $department->id,
            'name' => 'BEng Computer Engineering',
            'code' => 'BENG-CE',
            'degree_type' => 'BACHELOR',
        ]);

        $this->student = User::factory()->create(['role' => 'student']);
        $this->student->studentProfile()->updateOrCreate([], [
            'faculty_id' => $faculty->id,
            'department_id' => $department->id,
            'programme_id' => $programme->id,
            'matricule' => 'FE24A001',
            'level' => '400',
            'status' => 'active',
        ]);

        $type = RequestType::create([
            'name' => 'Transcript Request',
            'default_department_sequence' => [$department->id],
            'pickup_department_id' => $this->pickupOffice->id,
            'collection_instructions' => 'Records Office, first floor.',
        ]);

        $this->request = DocumentRequest::create([
            'student_id' => $this->student->id,
            'request_type_id' => $type->id,
            'status' => 'pending',
            'is_reopened' => false,
            'pickup_department_id' => $this->pickupOffice->id,
            'pickup_office_name_snapshot' => $this->pickupOffice->name,
        ]);

        $this->request->update(['status' => 'ready']);
        $this->request = $this->request->fresh();
    }

    public function test_ready_email_carries_the_receipt_as_a_pdf_attachment(): void
    {
        $mail = new RequestStatusUpdated($this->student, $this->request, 'ready');
        $attachments = $mail->attachments();

        $this->assertCount(1, $attachments);
        $this->assertSame('receipt-'.$this->request->receipt->code.'.pdf', $attachments[0]->as);
        $this->assertSame('application/pdf', $attachments[0]->mime);
    }

    public function test_the_sent_message_actually_carries_the_pdf_part(): void
    {
        // Prove the attachment survives MIME building, not just attachments().
        $mailer = Mail::mailer('array');
        $mailer->to($this->student)->send(
            new RequestStatusUpdated($this->student, $this->request, 'ready')
        );

        $messages = $mailer->getSymfonyTransport()->messages();
        $this->assertCount(1, $messages);

        $email = $messages[0]->getOriginalMessage();
        $attachments = $email->getAttachments();

        $this->assertCount(1, $attachments);
        $this->assertSame(
            'receipt-'.$this->request->receipt->code.'.pdf',
            $attachments[0]->getFilename()
        );
        $this->assertSame('application/pdf', $attachments[0]->getContentType());
    }

    public function test_the_email_body_names_the_attached_receipt(): void
    {
        $mail = new RequestStatusUpdated($this->student, $this->request, 'ready');

        $html = $mail->render();

        $this->assertStringContainsString('YOUR PICKUP RECEIPT IS ATTACHED', $html);
        $this->assertStringContainsString($mail->receiptFileName, $html);
    }

    public function test_the_queued_job_sends_the_attachment(): void
    {
        // The production path: the job builds the mailable inside the worker.
        config(['mail.default' => 'array']);

        (new \App\Jobs\SendRequestStatusNotification(
            $this->student,
            $this->request,
            'ready',
        ))->handle();

        $messages = Mail::mailer('array')->getSymfonyTransport()->messages();
        $this->assertCount(1, $messages);

        $attachments = $messages[0]->getOriginalMessage()->getAttachments();

        $this->assertCount(1, $attachments);
        $this->assertSame(
            'receipt-'.$this->request->receipt->code.'.pdf',
            $attachments[0]->getFilename()
        );
    }

    public function test_non_ready_statuses_carry_no_attachment(): void
    {
        $mail = new RequestStatusUpdated($this->student, $this->request, 'collected');

        $this->assertCount(0, $mail->attachments());
    }

    public function test_pdf_failure_does_not_block_the_email(): void
    {
        $this->mock(ReceiptDocument::class, function ($mock) {
            $mock->shouldReceive('pdf')->andThrow(new \RuntimeException('dompdf exploded'));
        });

        $mail = new RequestStatusUpdated($this->student, $this->request, 'ready');

        $this->assertCount(0, $mail->attachments());
        // The body must not promise an attachment that is not there.
        $this->assertStringNotContainsString(
            'YOUR PICKUP RECEIPT IS ATTACHED',
            $mail->render(),
        );
    }

    public function test_collected_notification_names_the_office(): void
    {
        Queue::fake();

        app(RequestStatusNotificationService::class)->notifyStudent($this->request, 'collected');

        $notification = Notification::where('user_id', $this->student->id)->latest('id')->firstOrFail();

        $this->assertStringContainsString('handed over', $notification->message);
        $this->assertStringContainsString('Transcripts & Records', $notification->message);
    }

    public function test_ready_notification_tells_the_student_to_bring_the_receipt(): void
    {
        Queue::fake();

        app(RequestStatusNotificationService::class)->notifyStudent($this->request, 'ready');

        $notification = Notification::where('user_id', $this->student->id)->latest('id')->firstOrFail();

        $this->assertStringContainsString('pickup receipt', $notification->message);
        $this->assertStringContainsString('student ID', $notification->message);
    }
}
