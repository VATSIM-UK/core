<?php

declare(strict_types=1);

namespace Tests\Feature\Training\Exams;

use App\Events\Training\Exams\ExamAccepted;
use App\Models\Atc\Position;
use App\Models\Booking;
use App\Models\Cts\ExamBooking;
use App\Models\Cts\Member;
use App\Models\Cts\PracticalExaminers;
use App\Models\Mship\Account;
use App\Notifications\Training\Exams\ExamAcceptedExaminerNotification;
use App\Notifications\Training\Exams\ExamAcceptedStudentNotification;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ExamAcceptedEventIntegrationTest extends TestCase
{
    use DatabaseTransactions;

    #[Test]
    public function it_triggers_all_listeners_for_an_exam_with_primary_and_secondary_examiners(): void
    {
        $studentAccount = Account::factory()->create(['email' => 'student@test.com']);
        $primaryExaminerAccount = Account::factory()->create(['email' => 'primary@test.com']);
        $secondaryExaminerAccount = Account::factory()->create(['email' => 'secondary@test.com']);
        $position = Position::factory()->create(['callsign' => 'EGLL_APP']);

        $student = Member::factory()->forAccount($studentAccount)->create();
        $primaryExaminer = Member::factory()->forAccount($primaryExaminerAccount)->create();
        $secondaryExaminer = Member::factory()->forAccount($secondaryExaminerAccount)->create();

        $examDate = Carbon::tomorrow();
        $examBooking = ExamBooking::factory()->create([
            'student_id' => $student->id,
            'exam' => 'APP',
            'position_1' => 'EGLL_APP',
            'taken' => 1,
            'finished' => ExamBooking::NOT_FINISHED_FLAG,
            'taken_date' => $examDate->format('Y-m-d'),
            'taken_from' => '10:00:00',
            'taken_to' => '12:00:00',
        ]);

        $practicalExaminers = PracticalExaminers::create([
            'examid' => $examBooking->id,
            'senior' => $primaryExaminer->id,
            'other' => $secondaryExaminer->id,
            'trainee' => null,
        ]);

        $examBooking->load(['student', 'examiners.primaryExaminer', 'examiners.secondaryExaminer']);

        $this->assertSame(0, Booking::where('type', Booking::TYPE_EXAM)->where('member_id', $studentAccount->id)->count());

        event(new ExamAccepted($examBooking));

        Notification::assertSentTo($studentAccount, ExamAcceptedStudentNotification::class);
        Notification::assertSentTo($primaryExaminerAccount, ExamAcceptedExaminerNotification::class);
        Notification::assertSentTo($secondaryExaminerAccount, ExamAcceptedExaminerNotification::class);

        $this->assertDatabaseHas('bookings', [
            'position_id' => $position->id,
            'member_id' => $studentAccount->id,
            'type' => Booking::TYPE_EXAM,
            'bookable_id' => $examBooking->id,
        ]);

        $this->assertSame(1, Booking::where('type', Booking::TYPE_EXAM)->where('member_id', $studentAccount->id)->count());
    }
}
