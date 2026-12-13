<?php

namespace App\Notifications\Training\Mentoring;

use App\Enums\EmailType;
use App\Models\Cts\Session;
use App\Notifications\Contracts\HasEmailType;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class MentoringSessionCancelledTrainingPlaceRemovedNotification extends Notification implements HasEmailType
{
    use Queueable;

    public function __construct(
        private Session $session,
    ) {}

    public function getEmailType(): EmailType
    {
        return EmailType::MentorSessionCancelled;
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->from(config('mail.from.address'), 'VATSIM UK - Training Department')
            ->subject('VATSIM UK - Mentoring Session Cancelled')
            ->view('emails.training.mentoring.session_cancelled_training_place_removed', [
                'recipient' => $notifiable,
                'session' => $this->session,
                'studentName' => $this->session->studentAccount()?->name ?? 'Your student',
            ]);
    }
}
