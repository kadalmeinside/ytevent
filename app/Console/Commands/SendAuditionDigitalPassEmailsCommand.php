<?php

namespace App\Console\Commands;

use App\Models\AuditionParticipant;
use App\Models\EmailNotificationLog;
use App\Models\Event;
use App\Services\EmailNotificationService;
use Illuminate\Console\Command;

class SendAuditionDigitalPassEmailsCommand extends Command
{
    protected $signature = 'app:send-audition-digital-pass-emails
                            {--event= : Filter berdasarkan ID atau slug event}
                            {--force : Tetap kirim meskipun sudah pernah tercatat di email_notification_logs}
                            {--dry-run : Simulasikan daftar penerima tanpa membuat job email}';

    protected $description = 'Mengirimkan job email Digital Pass untuk peserta audisi yang sudah berstatus lolos screening (passed)';

    public function handle(EmailNotificationService $emailService): int
    {
        $eventOption = $this->option('event');
        $force = (bool) $this->option('force');
        $dryRun = (bool) $this->option('dry-run');

        $event = null;
        if ($eventOption !== null && $eventOption !== '') {
            $event = Event::query()
                ->where('id', $eventOption)
                ->orWhere('slug', $eventOption)
                ->first();

            if (! $event) {
                $this->error("Event '{$eventOption}' tidak ditemukan.");

                return self::FAILURE;
            }
        }

        $query = AuditionParticipant::query()
            ->with(['user', 'event', 'eventSession'])
            ->where('screening_status', 'passed')
            ->when($event, fn ($q) => $q->where('event_id', $event->id))
            ->orderBy('id');

        $total = (clone $query)->count();
        if ($total === 0) {
            $this->info('Tidak ada peserta audisi berstatus lolos screening (passed) yang ditemukan.');

            return self::SUCCESS;
        }

        $dispatched = 0;
        $skippedNoEmail = 0;
        $skippedAlreadyLogged = 0;

        $query->chunkById(100, function ($participants) use ($emailService, $force, $dryRun, &$dispatched, &$skippedNoEmail, &$skippedAlreadyLogged) {
            foreach ($participants as $participant) {
                $recipientEmail = $participant->user?->email;
                if (! $recipientEmail) {
                    $skippedNoEmail++;
                    continue;
                }

                if (! $force) {
                    $alreadyLogged = EmailNotificationLog::query()
                        ->where('mailable_type', 'AuditionScreeningResultMail')
                        ->where('event_id', $participant->event_id)
                        ->where('recipient_email', $recipientEmail)
                        ->whereIn('status', [EmailNotificationLog::STATUS_QUEUED, EmailNotificationLog::STATUS_SENT])
                        ->where('subject', 'like', "%{$participant->full_name}%")
                        ->exists();

                    if ($alreadyLogged) {
                        $skippedAlreadyLogged++;
                        continue;
                    }
                }

                if ($dryRun) {
                    $this->line("[DRY-RUN] {$participant->registration_number} - {$participant->full_name} -> {$recipientEmail}");
                    $dispatched++;
                    continue;
                }

                $emailService->sendAuditionScreeningResult($participant, 'passed');
                $dispatched++;
            }
        });

        $prefix = $dryRun ? '[DRY-RUN] ' : '';
        $this->info("{$prefix}Selesai memproses {$total} peserta lolos screening.");
        $this->line("- Job email dibuat: {$dispatched}");
        $this->line("- Dilewati (sudah pernah dikirim/antre): {$skippedAlreadyLogged}");
        $this->line("- Dilewati (email user kosong): {$skippedNoEmail}");

        return self::SUCCESS;
    }
}
