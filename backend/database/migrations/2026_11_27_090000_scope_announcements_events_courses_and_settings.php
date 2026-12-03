<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Closes gaps found when the code was checked against the design document.
 *
 *  - announcements and calendar_events get a university_id, so an item that is
 *    not tied to a course belongs to one university (NULL = platform-wide,
 *    created by a platform administrator only). Before this, a
 *    "university-wide" item was shown to every university.
 *  - courses get a department_id, so department administrators can be scoped
 *    to the courses of their own department, as the permission matrix says.
 *  - system_settings holds the few platform settings a platform administrator
 *    may change.
 *  - audit_log_holds keeps chosen audit records past the retention period
 *    ("unless they are required"); prune_audit_logs() skips them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('announcements', function (Blueprint $table): void {
            $table->foreignId('university_id')->nullable()->after('course_id')->constrained()->cascadeOnDelete();
            $table->index(['university_id', 'published_at']);
        });
        Schema::table('calendar_events', function (Blueprint $table): void {
            $table->foreignId('university_id')->nullable()->after('course_id')->constrained()->cascadeOnDelete();
            $table->index(['university_id', 'starts_at']);
        });
        Schema::table('courses', function (Blueprint $table): void {
            $table->foreignId('department_id')->nullable()->after('university_id')->constrained()->restrictOnDelete();
        });

        // Existing rows: take the university from the course, otherwise from the
        // author. Course departments come from the course's programmes.
        foreach (['announcements', 'calendar_events'] as $table) {
            DB::statement("UPDATE {$table} t SET university_id = c.university_id FROM courses c WHERE t.course_id = c.id");
            DB::statement("UPDATE {$table} t SET university_id = u.university_id FROM users u WHERE t.course_id IS NULL AND t.created_by = u.id");
        }
        DB::statement(<<<'SQL'
UPDATE courses c SET department_id = d.department_id
FROM (
  SELECT cp.course_id, MIN(pd.department_id) AS department_id
  FROM course_program cp
  JOIN program_department pd ON pd.program_id = cp.program_id
  GROUP BY cp.course_id
) d
WHERE c.id = d.course_id AND c.department_id IS NULL
SQL);

        Schema::create('system_settings', function (Blueprint $table): void {
            $table->string('key', 80)->primary();
            $table->text('value');
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
        });

        Schema::create('audit_log_holds', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('audit_log_id')->unique()->constrained('audit_logs')->restrictOnDelete();
            $table->string('reason', 500);
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('created_at')->useCurrent();
        });

        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        // Same function as before, except held records are never removed.
        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION prune_audit_logs(p_retention_days integer) RETURNS bigint
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS
$$
DECLARE
  removed bigint;
BEGIN
  IF p_retention_days IS NULL OR p_retention_days < 30 THEN
    RAISE EXCEPTION 'Audit logs must be kept for at least 30 days (got %)', p_retention_days;
  END IF;

  PERFORM set_config('margin.audit_prune', 'on', true);
  DELETE FROM audit_logs a
  WHERE a.created_at < now() - make_interval(days => p_retention_days)
    AND NOT EXISTS (SELECT 1 FROM audit_log_holds h WHERE h.audit_log_id = a.id);
  GET DIAGNOSTICS removed = ROW_COUNT;
  PERFORM set_config('margin.audit_prune', '', true);

  RETURN removed;
END
$$;

REVOKE ALL ON FUNCTION prune_audit_logs(integer) FROM PUBLIC;

DO $$
BEGIN
  IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'margin_app') THEN
    GRANT EXECUTE ON FUNCTION prune_audit_logs(integer) TO margin_app;
    GRANT SELECT, INSERT, UPDATE ON system_settings TO margin_app;
    REVOKE DELETE ON system_settings FROM margin_app;
    -- A hold can be placed and released, never rewritten.
    GRANT SELECT, INSERT, DELETE ON audit_log_holds TO margin_app;
    REVOKE UPDATE ON audit_log_holds FROM margin_app;
    GRANT USAGE, SELECT ON SEQUENCE audit_log_holds_id_seq TO margin_app;
  END IF;
END
$$;
SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION prune_audit_logs(p_retention_days integer) RETURNS bigint
LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS
$$
DECLARE
  removed bigint;
BEGIN
  IF p_retention_days IS NULL OR p_retention_days < 30 THEN
    RAISE EXCEPTION 'Audit logs must be kept for at least 30 days (got %)', p_retention_days;
  END IF;
  PERFORM set_config('margin.audit_prune', 'on', true);
  DELETE FROM audit_logs WHERE created_at < now() - make_interval(days => p_retention_days);
  GET DIAGNOSTICS removed = ROW_COUNT;
  PERFORM set_config('margin.audit_prune', '', true);
  RETURN removed;
END
$$;
SQL);
        }
        Schema::dropIfExists('audit_log_holds');
        Schema::dropIfExists('system_settings');
        Schema::table('courses', fn (Blueprint $table) => $table->dropConstrainedForeignId('department_id'));
        Schema::table('calendar_events', fn (Blueprint $table) => $table->dropConstrainedForeignId('university_id'));
        Schema::table('announcements', fn (Blueprint $table) => $table->dropConstrainedForeignId('university_id'));
    }
};
