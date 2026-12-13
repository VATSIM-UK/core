@extends('emails.messages.post')

@section('body')
	<p>{{ $studentName }}'s training place for {{ $session->position }} has been removed, so your mentoring session which was due to take place on {{ $session->position }} on {{ \Carbon\Carbon::parse($session->taken_date)->format('l jS M y') }} at {{ \Carbon\Carbon::parse($session->taken_from)->format('H:i') }}Z has been cancelled.</p>

	<p>We apologise for any inconvenience caused. If you are still available:</p>

	<ul>
		<li>Please consider picking up another session if there is sufficient availability in the system.</li>
		<li>If the session was due to take place within the next 24 hours, please solicit the availability of students in the training group's students channel in the VATSIM UK Discord.</li>
		<li>If no students are available, please try to support other mentoring by other controlling adjacent positions or flying.</li>
	</ul>

	<p>To stop receiving these alerts, you can amend your email settings in the <a href="{{ route('filament.training.pages.email-settings') }}">Training Panel</a>.</p>
@stop

@section('signature')
	VATSIM UK Training Department
@stop
