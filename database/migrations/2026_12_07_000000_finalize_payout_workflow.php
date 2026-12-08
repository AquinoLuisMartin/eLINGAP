<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('benefit_schedules', function (Blueprint $table) {
            $table->text('remarks')->nullable();
            $table->foreignId('started_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
        });
        Schema::table('benefit_entitlements', function (Blueprint $table) {
            $table->foreignId('release_held_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('release_session', 64)->nullable();
        });
        Schema::table('benefit_schedule_recipients', function (Blueprint $table) {
            $table->decimal('allocated_amount', 12, 2)->nullable();
        });
        Schema::table('benefit_payments', function (Blueprint $table) {
            $table->timestampTz('actual_claimed_at')->nullable();
            $table->timestampTz('documentary_verified_at')->nullable();
            $table->string('presented_id_type', 100)->nullable();
            $table->text('remarks')->nullable();
        });
        Schema::table('payout_schedules', function (Blueprint $table) {
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('closed_at')->nullable();
            $table->foreignId('started_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
        });

        DB::statement(<<<'SQL'
            UPDATE benefit_schedules AS schedule
            SET started_at = payment.encoded_at, started_by = payment.recorded_by
            FROM (
                SELECT DISTINCT ON (benefit_schedule_id)
                    benefit_schedule_id, coalesce(created_at, paid_at) AS encoded_at, recorded_by
                FROM benefit_payments
                WHERE reversed_at IS NULL
                ORDER BY benefit_schedule_id, coalesce(created_at, paid_at), id
            ) AS payment
            WHERE schedule.id = payment.benefit_schedule_id AND schedule.status = 'APPROVED' AND schedule.started_at IS NULL
            SQL);

        DB::unprepared(<<<'SQL'
            ALTER TABLE benefit_entitlements ADD CONSTRAINT benefit_entitlement_release_owner
            CHECK ((release_held_by IS NULL) = (release_session IS NULL));

            ALTER TABLE benefit_payments ADD CONSTRAINT benefit_payment_documentary_verification
            CHECK (documentary_verified_at IS NULL OR
                (claimant_type = 'REPRESENTATIVE' AND authorization_verified IS TRUE AND nullif(btrim(presented_id_type), '') IS NOT NULL));

            CREATE OR REPLACE FUNCTION protect_confirmed_payout() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                RAISE EXCEPTION 'Confirmed payouts are immutable' USING ERRCODE = '23514';
            END;
            $$;

            CREATE TRIGGER protect_benefit_payment BEFORE UPDATE OR DELETE ON benefit_payments
            FOR EACH ROW EXECUTE FUNCTION protect_confirmed_payout();

            CREATE TRIGGER protect_released_payout BEFORE UPDATE OR DELETE ON payouts
            FOR EACH ROW WHEN (OLD.status = 'RELEASED') EXECUTE FUNCTION protect_confirmed_payout();

            CREATE TRIGGER protect_claimed_entitlement BEFORE UPDATE OR DELETE ON benefit_entitlements
            FOR EACH ROW WHEN (OLD.status = 'CLAIMED') EXECUTE FUNCTION protect_confirmed_payout();

            CREATE TRIGGER protect_completed_schedule BEFORE UPDATE OR DELETE ON benefit_schedules
            FOR EACH ROW WHEN (OLD.status = 'CLOSED') EXECUTE FUNCTION protect_confirmed_payout();

            CREATE TRIGGER protect_completed_legacy_schedule BEFORE UPDATE OR DELETE ON payout_schedules
            FOR EACH ROW WHEN (OLD.status IN ('CLOSED', 'COMPLETED')) EXECUTE FUNCTION protect_confirmed_payout();
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER protect_completed_legacy_schedule ON payout_schedules;
            DROP TRIGGER protect_completed_schedule ON benefit_schedules;
            DROP TRIGGER protect_claimed_entitlement ON benefit_entitlements;
            DROP TRIGGER protect_released_payout ON payouts;
            DROP TRIGGER protect_benefit_payment ON benefit_payments;
            DROP FUNCTION protect_confirmed_payout();
            ALTER TABLE benefit_payments DROP CONSTRAINT benefit_payment_documentary_verification;
            ALTER TABLE benefit_entitlements DROP CONSTRAINT benefit_entitlement_release_owner;
            SQL);
        Schema::table('benefit_payments', fn (Blueprint $table) => $table->dropColumn(['actual_claimed_at', 'documentary_verified_at', 'presented_id_type', 'remarks']));
        Schema::table('benefit_schedule_recipients', fn (Blueprint $table) => $table->dropColumn('allocated_amount'));
        Schema::table('benefit_entitlements', function (Blueprint $table) {
            $table->dropConstrainedForeignId('release_held_by');
            $table->dropColumn('release_session');
        });
        Schema::table('benefit_schedules', function (Blueprint $table) {
            $table->dropConstrainedForeignId('started_by');
            $table->dropConstrainedForeignId('closed_by');
            $table->dropColumn('remarks');
        });
        Schema::table('payout_schedules', function (Blueprint $table) {
            $table->dropConstrainedForeignId('started_by');
            $table->dropConstrainedForeignId('closed_by');
            $table->dropColumn(['started_at', 'closed_at']);
        });
    }
};
