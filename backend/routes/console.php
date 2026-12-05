<?php

use App\Models\AuditLog;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Foundation\Inspiring;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// For a lost authenticator and lost recovery codes. Only someone with access to
// the server can run it; the user is signed out everywhere and, if they are an
// administrator, has to enrol again at the next sign-in.
Artisan::command('margin:mfa-reset {email}', function (AuditLogger $audit) {
    $user = User::query()->where('email', $this->argument('email'))->first();
    if ($user === null) {
        $this->error('No user with that email address.');

        return 1;
    }
    $user->forceFill(['mfa_secret' => null, 'mfa_recovery_codes' => null, 'mfa_confirmed_at' => null])->save();
    $user->tokens()->delete();
    DB::table('sessions')->where('user_id', $user->id)->delete();
    $audit->record(null, 'mfa.reset_by_operator', $user, [], Request::create('/', 'POST'));
    $this->info("MFA removed for {$user->email}. All their sessions were ended.");

    return 0;
})->purpose('Remove a user\'s MFA enrolment (lost device)');

Artisan::command('audit:prune', function (): void {
    // Never shorter than 30 days, matching the database function's own floor.
    $days = max(30, (int) \App\Services\SystemSettings::get('audit_retention_days'));
    // On PostgreSQL the audit table is append-only, so expired records are
    // removed by a restricted database function, never by a direct DELETE.
    // Records under a hold (audit_log_holds) are kept whatever their age.
    $deleted = DB::getDriverName() === 'pgsql'
        ? (int) DB::selectOne('select prune_audit_logs(?) as removed', [$days])->removed
        : AuditLog::query()->where('created_at', '<', now()->subDays($days))
            ->whereNotIn('id', DB::table('audit_log_holds')->select('audit_log_id'))->delete();
    $this->info("Pruned {$deleted} expired audit log records.");
})->purpose('Remove audit logs older than the configured retention period');

Schedule::command('audit:prune')->dailyAt('03:30')->withoutOverlapping();
Schedule::command('sanctum:prune-expired --hours=24')->dailyAt('03:45')->withoutOverlapping();
// Storage limitation (docs/data-inventory.md): expired reset tokens are useless
// but still tie an email address to a request time, and failed queue jobs keep
// the notification payload. Neither is needed once it has expired or been looked at.
Schedule::command('auth:clear-resets')->dailyAt('04:00')->withoutOverlapping();
Schedule::command('queue:prune-failed --hours=720')->dailyAt('04:15')->withoutOverlapping();
