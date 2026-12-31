<?php

use App\Licensing\Feature;
use App\Services\LicenseService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

// Scheduled work of a GOLD feature runs only while the licence includes it:
// ->when($licensed(Feature::CampaignAuditor))
$licensed = fn (Feature $feature) => fn () => app(LicenseService::class)->allows($feature);

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
|--------------------------------------------------------------------------
| CRON Scheduler Configuration
|--------------------------------------------------------------------------
|
| Poniżej zdefiniowane są zadania CRON dla NetSendo.
| Aby uruchomić scheduler, dodaj do crontab serwera:
| * * * * * cd /path-to-your-project && php artisan schedule:run >> /dev/null 2>&1
|
*/

// Przetwarzanie kolejki emaili - co minutę
Schedule::command('cron:process-queue')
    ->everyMinute()
    ->withoutOverlapping()
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/cron-queue.log'));

// Przetwarzanie kolejki SMS - co minutę
Schedule::command('cron:process-sms-queue')
    ->everyMinute()
    ->withoutOverlapping()
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/cron-sms-queue.log'));

// Operacje dzienne (czyszczenie logów, etc.) - o 4:00
Schedule::command('cron:daily-maintenance')
    ->dailyAt('04:00')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/cron-daily.log'));

// One-to-one threads: removed 12 months after the last message, and when their person was deleted
// without model events (bulk delete)
Schedule::command('direct-mail:prune')
    ->dailyAt('03:40')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/direct-mail-prune.log'));

// GDPR: the clean-up after an erasure, when its job got lost
Schedule::command('gdpr:resume-sweeps')
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/gdpr-sweeps.log'));

// Czyszczenie starych kolejek Laravel (opcjonalne)
Schedule::command('queue:prune-batches --hours=48')
    ->dailyAt('04:30');

// Connector (remote MCP): expired codes, tokens and connections of apps that are gone
Schedule::command('connector:prune')
    ->dailyAt('04:40');

// Older uploads that a webserver would run as a script: moved out of the public folder.
// Hourly, so that it happens soon after an update without a step for the administrator.
Schedule::command('uploads:quarantine-scripts')
    ->hourlyAt(41)
    ->withoutOverlapping();

// Czyszczenie cache (opcjonalne, raz na tydzień)
Schedule::command('cache:prune-stale-tags')
    ->weekly()
    ->sundays()
    ->at('03:00');

// System Backup (Baza danych + Pliki)
Schedule::command('backup:run')
    ->dailyAt('02:00')
    ->withoutOverlapping()
    ->onOneServer()
    ->appendOutputTo(storage_path('logs/backup.log'));

Schedule::command('backup:clean')
    ->dailyAt('03:30')
    ->withoutOverlapping()
    ->onOneServer()
    ->appendOutputTo(storage_path('logs/backup.log'));

// Automatyzacje oparte na datach (urodziny, rocznice, konkretne daty) - co minutę
// Zabezpieczone wewnętrznym cachem przed wysłaniem duplikatów
Schedule::command('automations:process-date-triggers')
    ->everyMinute()
    ->withoutOverlapping()
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/cron-automations.log'));

// "subscriber_inactive" rules: subscribers quiet for the rule's days, up to 1000 per rule per run
Schedule::command('automations:process-inactivity')
    ->hourlyAt(23)
    ->withoutOverlapping()
    ->onOneServer()
    ->appendOutputTo(storage_path('logs/cron-automations.log'));

// Available NetSendo updates: runs hourly but asks GitHub only when the cached release list
// has expired (12-18 h) or a failed attempt's pause is over (UpdateCheckService)
Schedule::command('netsendo:check-updates')
    ->hourly()
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/cron-updates.log'));

// Weryfikacja licencji z serwerem zewnętrznym - raz dziennie o 6:00
Schedule::command('license:verify --deactivate')
    ->dailyAt('06:00')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/license-verify.log'));

// Opt-in, anonymous usage report (docs/TELEMETRY.md): checked hourly, sent once a day in this
// installation's own hour, only when the administrator has switched telemetry on
Schedule::command('netsendo:telemetry')
    ->hourlyAt(17)
    ->withoutOverlapping()
    ->runInBackground();

// GOLD kupiony na stronie Licencja: aktywacja klucza po potwierdzeniu płatności (gdy jest rozpoczęty zakup)
Schedule::command('license:claim-gold')
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/license-verify.log'));

// Test połączenia MCP - raz dziennie o 5:30
Schedule::command('mcp:test-connection --silent')
    ->dailyAt('05:30')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/mcp-status.log'));

// AI Campaign Audit - raz dziennie o 5:00
// Automatyczna analiza kampanii dla wszystkich użytkowników
Schedule::command('audit:run --all')
    ->when($licensed(Feature::CampaignAuditor))
    ->dailyAt('05:00')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/campaign-audit.log'));

// Czyszczenie logów Laravel - co godzinę sprawdza retencję
Schedule::command('logs:clean')
    ->hourly()
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/log-cleanup.log'));

// A/B Testing - Ewaluacja testów i automatyczny wybór zwycięzcy
Schedule::job(new \App\Jobs\ProcessAbTestsJob)
    ->everyFiveMinutes()
    ->withoutOverlapping();

// CRM Follow-up Sequences - Przetwarzanie zapisów i tworzenie zadań
Schedule::command('crm:process-follow-ups')
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/crm-follow-ups.log'));

// CRM Task Reminders - Wysyłka przypomnień o zadaniach
Schedule::command('crm:send-task-reminders')
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/crm-reminders.log'));

// CRM Overdue Tasks - Powiadomienia o zaległych zadaniach
Schedule::command('crm:check-overdue-tasks')
    ->hourly()
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/crm-overdue.log'));

// CRM Score Decay - Spadek punktów dla nieaktywnych kontaktów
Schedule::command('crm:process-score-decay')
    ->dailyAt('02:30')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/crm-score-decay.log'));

// Lejki - wznawianie zapisów po opóźnieniu, oczekiwanie na warunek i przypomnienia - co minutę
Schedule::command('funnels:process')
    ->everyMinute()
    ->withoutOverlapping()
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/cron-funnels.log'));

// Google Calendar - Czyszczenie osieroconych wydarzeń (wydarzenia dla usuniętych zadań)
Schedule::command('calendar:sync-orphaned-events')
    ->hourly()
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/calendar-orphaned-sync.log'));

// Google Calendar - Odświeżanie kanałów push notification
Schedule::command('calendar:refresh-channels')
    ->everyThreeHours()
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/calendar-channels.log'));

// Google Calendar - Synchronizacja oczekujących zadań (safety net dla niezsynchronizowanych)
Schedule::command('calendar:sync-pending-tasks')
    ->everyMinute()
    ->withoutOverlapping()
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/calendar-pending-sync.log'));

/*
|--------------------------------------------------------------------------
| Deliverability Shield Jobs
|--------------------------------------------------------------------------
*/

// Sprawdzanie konfiguracji DNS domen - co 6 godzin
Schedule::command('deliverability:check-domains')
    ->when($licensed(Feature::DeliverabilityShield))
    ->everySixHours()
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/deliverability-dns.log'));

// Analiza możliwych upgrade'ów polityki DMARC - raz dziennie o 7:00
Schedule::command('deliverability:upgrade-dmarc')
    ->when($licensed(Feature::DeliverabilityShield))
    ->dailyAt('07:00')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/deliverability-dmarc.log'));

// Mailbox Reputation Monitor - sprawdzanie domen na blacklistach - co 6 godzin
Schedule::command('mailbox:check-reputation')
    ->everySixHours()
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/mailbox-reputation.log'));

/*
|--------------------------------------------------------------------------
| NetSendo Mail Infrastructure (NMI) Jobs
|--------------------------------------------------------------------------
| These jobs only run when NMI is enabled.
*/

// NMI - MTA login file: saving an NMI mailbox writes it; this restores it after the
// shared volume was recreated. Sending through an NMI set up earlier needs no GOLD,
// so neither does this.
Schedule::command('nmi:sync-mta-auth')
    ->when(fn () => (bool) config('nmi.features.enabled'))
    ->everyTenMinutes()
    ->withoutOverlapping();

// NMI - Procesowanie aktualizacji IP warming - raz dziennie o 6:00
Schedule::command('nmi:process-warming')
    ->when($licensed(Feature::MailInfrastructure))
    ->dailyAt('06:00')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/nmi-warming.log'));

// NMI - Sprawdzanie IP na blacklistach - co 6 godzin
Schedule::command('nmi:check-blacklists')
    ->when($licensed(Feature::MailInfrastructure))
    ->everySixHours()
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/nmi-blacklists.log'));

// NMI - Rotacja kluczy DKIM (jeśli auto-rotate włączone) - raz w tygodniu
Schedule::command('nmi:rotate-dkim')
    ->when($licensed(Feature::MailInfrastructure))
    ->weekly()
    ->sundays()
    ->at('04:00')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/nmi-dkim.log'));

/*
|--------------------------------------------------------------------------
| Bounce Mailbox Monitoring
|--------------------------------------------------------------------------
| Skanowanie skrzynek IMAP w poszukiwaniu bounce-back emaili (DSN).
| Automatycznie oznacza subskrybentów jako bounced.
*/

// Bounce Mailbox Scanner - co 5 minut
Schedule::command('bounce:process-mailboxes')
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/bounce-mailbox.log'));

/*
|--------------------------------------------------------------------------
| Reply Inbox Monitoring
|--------------------------------------------------------------------------
| Skanowanie skrzynek IMAP, na które przychodzą odpowiedzi od subskrybentów.
| Odpowiedź trafia do historii kontaktu CRM, uruchamia automatyzacje
| „Kontakt odpowiedział” i scoring. Wiadomości nie są oznaczane jako przeczytane.
*/

// Reply Inbox Scanner - co 5 minut
Schedule::command('replies:process-mailboxes')
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/reply-mailbox.log'));

/*
|--------------------------------------------------------------------------
| Pixel — porzucone koszyki
|--------------------------------------------------------------------------
| Szuka koszyków (add_to_cart / checkout_started) bez zakupu i bez aktywności
| od godziny i wysyła PixelCartAbandoned, które uruchamia automatyzacje
| z wyzwalaczem pixel_cart_abandoned. Jeden trigger na koszyk.
*/

// Porzucone koszyki - co 15 minut
Schedule::command('pixel:detect-abandoned-carts')
    ->everyFifteenMinutes()
    ->withoutOverlapping()
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/pixel-abandoned-carts.log'));

/*
|--------------------------------------------------------------------------
| Brain AI Orchestration
|--------------------------------------------------------------------------
| Automatyczne uruchamianie Mózgu AI wg ustawień CRON per-user.
| Komenda sprawdza interwał każdego użytkownika i uruchamia orkiestrację.
*/

// Brain AI — Automatyczna orkiestracja (sprawdza per-user interwał)
Schedule::command('brain:run-cron')
    ->when($licensed(Feature::BrainAutonomy))
    ->everyFiveMinutes()
    ->withoutOverlapping()
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/brain-cron.log'));

// Brain plans that stalled or were left waiting are closed, so the Monitor and the activity bar
// show real work only (every plan, every licence)
Schedule::command('brain:close-stale-plans')
    ->hourly()
    ->withoutOverlapping();

// Brain using connected tools: old content and records of its tasks and tool calls (every
// licence: what was stored under GOLD has to go after it ends too)
Schedule::command('brain:operator-prune')
    ->dailyAt('04:50')
    ->withoutOverlapping();

// Calls nobody decided about expire, and tasks whose process died are ended (every licence: a
// task must not stay open after GOLD ends). The lock is short, so a killed run does not stop it
Schedule::command('brain:operator-tend')
    ->everyFiveMinutes()
    ->withoutOverlapping(30)
    ->runInBackground();

// Telegram bots whose webhook was set before it needed the secret token are set again with it
// (every licence: without GOLD the bot still answers with a notice). Done once per bot.
Schedule::command('brain:secure-telegram-webhooks')
    ->everyFiveMinutes()
    ->withoutOverlapping();

// Calendly connections made before their signing key was kept get a new webhook with one.
// Nothing to do once every connection has its key.
Schedule::command('calendly:renew-webhooks')
    ->everyFiveMinutes()
    ->withoutOverlapping();

// Semantic knowledge base (GOLD): embed entries that are missing or outdated — saved while the
// AI provider was down, before GOLD or before an embedding provider was added
Schedule::command('brain:index-knowledge')
    ->when($licensed(Feature::SemanticKnowledge))
    ->hourly()
    ->withoutOverlapping()
    ->runInBackground();

/*
|--------------------------------------------------------------------------
| Sales ledger
|--------------------------------------------------------------------------
| Payments no webhook wrote into the ledger, and buyers who became contacts
| after paying (every plan, every licence).
*/

// The lock lasts an hour, not a day: a killed run must not stop the net for a
// day, and two runs at once do no harm
Schedule::command('sales:sync-ledger')
    ->everyFiveMinutes()
    ->withoutOverlapping(60)
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/cron-sales-ledger.log'));

// Stripe events older than 90 days leave the journal, reaction items older than
// 12 months go (every licence)
Schedule::command('stripe:prune')
    ->dailyAt('04:10')
    ->withoutOverlapping();

// What no Stripe event brought is added, and the sums are compared with Stripe (every
// licence). A connection whose event delivery NetSendo did not set up is read every hour, and
// once a week every one further back: a payment can go through days after it was made.
// The lock lasts an hour: a killed run must not stop the net for a day, and two runs at
// once do no harm
Schedule::command('stripe:reconcile')
    ->dailyAt('03:40')
    ->withoutOverlapping(60)
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/cron-stripe-reconcile.log'));

Schedule::command('stripe:reconcile --days=1 --without-events')
    ->hourly()
    ->withoutOverlapping(60)
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/cron-stripe-reconcile.log'));

Schedule::command('stripe:reconcile --days=35')
    ->weeklyOn(0, '04:10')
    ->withoutOverlapping(60)
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/cron-stripe-reconcile.log'));

// A sleeping Cloud instance (NETSENDO_DORMANT) runs no scheduled work: nothing is sent,
// synced or checked until the owner resumes it (App\Http\Middleware\DormantMode)
if (config('netsendo.dormant')) {
    foreach (Schedule::events() as $event) {
        $event->skip(fn () => true);
    }
}
