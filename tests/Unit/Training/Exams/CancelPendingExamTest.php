<?php

namespace Tests\Unit\Training\Exams;

use App\Models\Booking;
use App\Models\Cts\Booking as CtsBooking;
use App\Models\Cts\ExamBooking;
use App\Models\Cts\ExamSetup;
use App\Models\Cts\Member;
use App\Models\Cts\PracticalExaminers;
use App\Models\Mship\Account;
use App\Notifications\Training\Exams\ExamCancelledByExaminerStudentNotification;
use App\Notifications\Training\Exams\ExamCancelledExaminerNotification;
use App\Notifications\Training\Exams\ExamCancelledStudentNotification;
use App\Notifications\Training\Exams\ExamSessionCancelledForCoExaminerNotification;
use App\Services\Training\CancelPendingExamService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\View;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class CancelPendingExamTest extends TestCase
{
    private CancelPendingExamService $service;

    protected Account $studentAccount;

    protected Member $studentMember;

    protected Account $examinerAccount;

    protected Member $examinerMember;

    protected ExamBooking $examBooking;

    protected ExamSetup $examSetup;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = new CancelPendingExamService;

        $this->studentAccount = Account::factory()->create();
        $this->studentMember = Member::factory()->forAccount($this->studentAccount)->create();

        $this->examinerAccount = Account::factory()->create();
        $this->examinerMember = Member::factory()->forAccount($this->examinerAccount)->create(['examiner' => true]);

        $this->examBooking = ExamBooking::factory()->create([
            'student_id' => $this->studentMember->id,
            'taken' => 1,
            'taken_date' => now()->addDays(3)->format('Y-m-d'),
            'taken_from' => '14:00:00',
            'taken_to' => '16:00:00',
            'exmr_id' => $this->examinerMember->id,
            'exmr_rating' => 3,
            'time_book' => now(),
            'finished' => ExamBooking::NOT_FINISHED_FLAG,
            'exam' => 'TWR',
            'position_1' => 'EGKK_TWR',
            'student_rating' => 1,
        ]);

        $this->examSetup = ExamSetup::create([
            'rts_id' => 1,
            'student_id' => $this->studentMember->id,
            'position_1' => 'EGKK_TWR',
            'exam' => 'TWR',
            'bookid' => $this->examBooking->id,
            'booked' => 1,
        ]);

        PracticalExaminers::create([
            'examid' => $this->examBooking->id,
            'senior' => $this->examinerMember->id,
        ]);
    }

    #[Test]
    public function cancel_by_student_resets_exam_state_and_notifies(): void
    {
        $ctsBooking = CtsBooking::factory()->create([
            'date' => $this->examBooking->taken_date,
            'from' => $this->examBooking->taken_from,
            'to' => $this->examBooking->taken_to,
            'position' => $this->examBooking->position_1,
            'member_id' => $this->examBooking->student_id,
            'type' => 'EX',
        ]);

        Booking::create([
            'position_id' => null,
            'member_id' => $this->studentAccount->id,
            'type' => Booking::TYPE_EXAM,
            'starts_at' => $this->examBooking->taken_date.' '.$this->examBooking->taken_from,
            'ends_at' => $this->examBooking->taken_date.' '.$this->examBooking->taken_to,
            'bookable_type' => ExamBooking::class,
            'bookable_id' => $this->examBooking->id,
            'cts_booking_id' => $ctsBooking->id,
        ]);

        $this->assertDatabaseHas('bookings', [
            'member_id' => $this->studentAccount->id,
            'type' => Booking::TYPE_EXAM,
            'bookable_type' => ExamBooking::class,
            'bookable_id' => $this->examBooking->id,
        ]);

        $reason = 'I have a scheduling conflict.';

        $this->service->cancelByStudent($this->examBooking, $reason, $this->studentAccount);

        // Booking taken fields are reset to the pre-acceptance state.
        $this->examBooking->refresh();

        $this->assertEquals(0, $this->examBooking->taken);
        $this->assertNull($this->examBooking->taken_date);
        $this->assertNull($this->examBooking->taken_from);
        $this->assertNull($this->examBooking->taken_to);
        $this->assertNull($this->examBooking->exmr_id);
        $this->assertNull($this->examBooking->exmr_rating);
        $this->assertNull($this->examBooking->time_book);

        // Core and CTS bookings are deleted.
        $this->assertDatabaseMissing('bookings', [
            'bookable_type' => ExamBooking::class,
            'bookable_id' => $this->examBooking->id,
        ]);
        $this->assertDatabaseMissing('bookings', ['id' => $ctsBooking->id], 'cts');

        // Exam setup booked flag is reset and the practical examiner record removed.
        $this->assertEquals(0, $this->examSetup->refresh()->booked);
        $this->assertDatabaseMissing('practical_examiners', ['examid' => $this->examBooking->id], 'cts');

        $this->assertDatabaseHas('cancel_reason', [
            'sesh_id' => $this->examBooking->id,
            'sesh_type' => 'EX',
            'reason' => $reason,
            'used' => 0,
            'reason_by' => $this->studentMember->id], 'cts');

        Notification::assertSentTo(
            $this->studentAccount,
            ExamCancelledStudentNotification::class,
            function (ExamCancelledStudentNotification $notification): bool {
                $mail = $notification->toMail($this->studentAccount);
                $html = View::make($mail->view, $mail->data())->render();

                return $mail->viewData['examBooking']->id === $this->examBooking->id
                    && str_contains($html, 'has been successfully cancelled');
            },
        );

        Notification::assertSentTo(
            $this->examinerAccount,
            ExamCancelledExaminerNotification::class,
            function (ExamCancelledExaminerNotification $notification) use ($reason): bool {
                $mail = $notification->toMail($this->examinerAccount);

                return $mail->viewData['reason'] === $reason
                    && $mail->viewData['examBooking']->id === $this->examBooking->id;
            },
        );
    }

    #[Test]
    public function it_rejects_cancellation_by_unauthorised_accounts(): void
    {
        $stranger = Account::factory()->create();

        $this->assertThrows(
            fn () => $this->service->cancelByStudent($this->examBooking, 'No access.', $stranger),
            AuthorizationException::class,
        );

        $this->assertThrows(
            fn () => $this->service->cancelByExaminer($this->examBooking, 'No access.', $stranger),
            AuthorizationException::class,
        );

        $this->assertThrows(
            fn () => $this->service->cancelByExaminer($this->examBooking, 'Wrong API.', $this->studentAccount),
            AuthorizationException::class,
        );

        // The assigned examiner without the conduct permission cannot cancel.
        $this->assertThrows(
            fn () => $this->service->cancelByExaminer($this->examBooking, 'No permission.', $this->examinerAccount),
            AuthorizationException::class,
        );

        // An examiner with the conduct permission cannot use the student API.
        $this->examinerAccount->givePermissionTo('training.exams.conduct.twr');

        $this->assertThrows(
            fn () => $this->service->cancelByStudent($this->examBooking, 'Wrong API.', $this->examinerAccount),
            AuthorizationException::class,
        );

        $this->assertEquals(1, $this->examBooking->fresh()->taken);
    }

    #[Test]
    public function it_resets_booking_and_notifies_student_and_co_examiner_when_cancelled_by_examiner(): void
    {
        $coExaminerAccount = Account::factory()->create();
        $coExaminerMember = Member::factory()->forAccount($coExaminerAccount)->create();
        $this->examBooking->examiners->update(['other' => $coExaminerMember->id]);

        $this->examinerAccount->givePermissionTo('training.exams.conduct.twr');
        $this->service->cancelByExaminer($this->examBooking, 'Department decision.', $this->examinerAccount);

        $this->assertEquals(0, $this->examBooking->fresh()->taken);

        Notification::assertSentTo(
            $this->studentAccount,
            ExamCancelledByExaminerStudentNotification::class,
            function (ExamCancelledByExaminerStudentNotification $notification): bool {
                $mail = $notification->toMail($this->studentAccount);

                return $mail->subject === 'Your practical exam has been cancelled'
                    && $mail->viewData['cancelledByExaminer']->id === $this->examinerAccount->id
                    && $mail->viewData['examBooking']->id === $this->examBooking->id;
            },
        );
        Notification::assertSentTo(
            $coExaminerAccount,
            ExamSessionCancelledForCoExaminerNotification::class,
            function (ExamSessionCancelledForCoExaminerNotification $notification) use ($coExaminerAccount): bool {
                $mail = $notification->toMail($coExaminerAccount);

                return $mail->viewData['cancelledByExaminer']->id === $this->examinerAccount->id;
            },
        );
        Notification::assertNotSentTo($this->examinerAccount, ExamSessionCancelledForCoExaminerNotification::class);
        Notification::assertNotSentTo($this->examinerAccount, ExamCancelledExaminerNotification::class);
        Notification::assertNotSentTo($this->studentAccount, ExamCancelledStudentNotification::class);
    }
}
