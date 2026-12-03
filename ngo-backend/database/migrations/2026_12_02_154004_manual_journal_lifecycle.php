<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Manual journal lifecycle: draft -> submitted -> posted with maker-checker.
 * Machine journals keep the atomic posting -> posted path. Transition matrix is
 * enforced in plpgsql (ported from Sarraf's V058 design): submit freezes content,
 * only the posting path can flip submitted -> posted, drafts are the only
 * deletable rows. journal_number/period_id become nullable because drafts
 * allocate them at approval time, not at creation.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('journal_entries', function (Blueprint $table) {
            $table->string('journal_number', 30)->nullable()->change();
            $table->foreignId('period_id')->nullable()->change();
            $table->foreignId('submitted_by')->nullable()->after('created_by')->constrained('users')->nullOnDelete();
            $table->timestamp('submitted_at')->nullable()->after('submitted_by');
            $table->text('rejection_reason')->nullable()->after('submitted_at');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE journal_entries DROP CONSTRAINT journal_entries_status_check');
            DB::statement("ALTER TABLE journal_entries ADD CONSTRAINT journal_entries_status_check CHECK (status IN ('posting','draft','submitted','posted','reversed'))");
        } else {
            Schema::table('journal_entries', function (Blueprint $table) {
                $table->string('status', 12)->default('posting')->change();
            });
        }

        Schema::create('gl_checker_designations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('effective_from');
            $table->timestamp('effective_to')->nullable();
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->index(['organization_id', 'user_id', 'active']);
        });

        if (DB::getDriverName() === 'pgsql') {
            // The original trigger only fired on UPDATE/DELETE; the lifecycle
            // matrix also governs INSERT, so the trigger must be recreated.
            DB::unprepared(<<<'SQL'
DROP TRIGGER IF EXISTS trg_journal_entries_guard ON journal_entries;

CREATE OR REPLACE FUNCTION journal_entry_guard() RETURNS trigger AS $$
BEGIN
  IF TG_OP = 'INSERT' THEN
    IF NEW.status NOT IN ('posting', 'draft') THEN
      RAISE EXCEPTION 'JOURNAL_TRANSITION_INVALID: new entries must start as posting or draft';
    END IF;
    RETURN NEW;
  END IF;

  IF TG_OP = 'DELETE' THEN
    IF OLD.status <> 'draft' THEN
      RAISE EXCEPTION 'journal_entries are immutable; post a reversal journal instead';
    END IF;
    RETURN OLD;
  END IF;

  -- Drafts are freely editable while they remain drafts.
  IF OLD.status = 'draft' AND NEW.status = 'draft' THEN
    RETURN NEW;
  END IF;

  -- Submit freezes content: only the submission fields may change.
  IF OLD.status = 'draft' AND NEW.status = 'submitted'
     AND (to_jsonb(NEW) - ARRAY['status','submitted_by','submitted_at','rejection_reason','updated_at'])
         IS NOT DISTINCT FROM (to_jsonb(OLD) - ARRAY['status','submitted_by','submitted_at','rejection_reason','updated_at']) THEN
    RETURN NEW;
  END IF;

  -- Rejection returns the entry to draft for correction; only rejection fields change.
  IF OLD.status = 'submitted' AND NEW.status = 'draft'
     AND (to_jsonb(NEW) - ARRAY['status','rejection_reason','updated_at'])
         IS NOT DISTINCT FROM (to_jsonb(OLD) - ARRAY['status','rejection_reason','updated_at']) THEN
    RETURN NEW;
  END IF;

  -- Posting allocates number/period and stamps the checker; nothing else may change.
  IF OLD.status = 'submitted' AND NEW.status = 'posted'
     AND (to_jsonb(NEW) - ARRAY['status','journal_number','period_id','posted_by','posted_at','updated_at'])
         IS NOT DISTINCT FROM (to_jsonb(OLD) - ARRAY['status','journal_number','period_id','posted_by','posted_at','updated_at']) THEN
    RETURN NEW;
  END IF;

  -- Machine path: atomic posting -> posted flip, financial fields frozen.
  IF OLD.status = 'posting' AND NEW.status = 'posted'
     AND NEW.journal_number = OLD.journal_number
     AND NEW.event = OLD.event
     AND NEW.entry_date = OLD.entry_date
     AND NEW.period_id IS NOT DISTINCT FROM OLD.period_id
     AND NEW.currency = OLD.currency
     AND NEW.fx_rate = OLD.fx_rate
     AND NEW.source_type IS NOT DISTINCT FROM OLD.source_type
     AND NEW.source_id IS NOT DISTINCT FROM OLD.source_id
     AND NEW.branch_id IS NOT DISTINCT FROM OLD.branch_id
     AND NEW.reverses_id IS NOT DISTINCT FROM OLD.reverses_id THEN
    RETURN NEW;
  END IF;

  IF OLD.status = 'posted' AND NEW.status = 'reversed'
     AND NEW.journal_number IS NOT DISTINCT FROM OLD.journal_number
     AND NEW.event = OLD.event
     AND NEW.entry_date = OLD.entry_date
     AND NEW.period_id IS NOT DISTINCT FROM OLD.period_id
     AND NEW.currency = OLD.currency
     AND NEW.fx_rate = OLD.fx_rate
     AND NEW.source_type IS NOT DISTINCT FROM OLD.source_type
     AND NEW.source_id IS NOT DISTINCT FROM OLD.source_id
     AND NEW.branch_id IS NOT DISTINCT FROM OLD.branch_id
     AND NEW.reverses_id IS NOT DISTINCT FROM OLD.reverses_id THEN
    RETURN NEW;
  END IF;

  RAISE EXCEPTION 'posted journal_entries are immutable; post a reversal journal instead';
END;
$$ LANGUAGE plpgsql;

CREATE TRIGGER trg_journal_entries_guard
  BEFORE INSERT OR UPDATE OR DELETE ON journal_entries
  FOR EACH ROW EXECUTE FUNCTION journal_entry_guard();

CREATE OR REPLACE FUNCTION journal_line_guard() RETURNS trigger AS $$
DECLARE s text;
BEGIN
  IF TG_OP = 'INSERT' THEN
    SELECT status INTO s FROM journal_entries WHERE id = NEW.journal_entry_id;
    IF s NOT IN ('posting', 'draft') THEN
      RAISE EXCEPTION 'journal lines may only change while the entry is posting or draft';
    END IF;
    RETURN NEW;
  END IF;
  SELECT status INTO s FROM journal_entries WHERE id = OLD.journal_entry_id;
  IF s NOT IN ('posting', 'draft') THEN
    RAISE EXCEPTION 'journal_lines of a posted journal are immutable';
  END IF;
  RETURN COALESCE(NEW, OLD);
END;
$$ LANGUAGE plpgsql;
SQL);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('gl_checker_designations');
        Schema::table('journal_entries', function (Blueprint $table) {
            $table->dropConstrainedForeignId('submitted_by');
            $table->dropColumn(['submitted_at', 'rejection_reason']);
        });
        // Narrowing the status set and restoring NOT NULL requires data cleanup;
        // the down migration is intentionally not lossless-safe. Restore from backup.
    }
};
