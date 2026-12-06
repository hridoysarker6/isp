<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Billing, payments, recharge, incoming money and SMS (docs/08 §২.৫, §২.১১). All money is integer poisha. */
return new class extends Migration
{
    protected $connection = 'tenant';

    public function up(): void
    {
        $s = Schema::connection('tenant');

        $s->table('connections', function (Blueprint $t): void {
            $t->unsignedTinyInteger('validity_anchor_day')->nullable();
            $t->date('valid_from')->nullable();
        });

        $s->create('invoices', function (Blueprint $t): void {
            $t->id();
            $t->uuid('uuid')->unique();
            $t->string('invoice_no', 40)->unique();
            $t->unsignedBigInteger('customer_id');
            $t->string('billing_mode', 20)->default('per_connection');
            $t->unsignedBigInteger('connection_id')->nullable();
            $t->string('type', 20)->default('subscription'); // subscription | connection_fee | late_fee | adjustment | other
            $t->date('period_start')->nullable();
            $t->date('period_end')->nullable();
            $t->date('issue_date');
            $t->date('due_date');
            $t->bigInteger('subtotal_minor')->default(0);
            $t->bigInteger('discount_minor')->default(0);
            $t->bigInteger('vat_minor')->default(0);
            $t->bigInteger('total_minor')->default(0);
            $t->bigInteger('paid_minor')->default(0);       // cache of allocations + wallet applications
            $t->bigInteger('credited_minor')->default(0);
            $t->bigInteger('written_off_minor')->default(0);
            $t->string('status', 12)->default('issued');     // draft | issued | partial | paid | void | written_off
            $t->date('revenue_recognized_at')->nullable();
            $t->unsignedBigInteger('voided_by')->nullable();
            $t->string('void_reason', 255)->nullable();
            $t->unsignedBigInteger('journal_id')->nullable();
            $t->json('policy_snapshot')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
            $t->index(['customer_id', 'status']);
            $t->index(['status', 'due_date']);
            $t->index('connection_id');
            $t->foreign('customer_id')->references('id')->on('customers');
        });

        $s->create('invoice_items', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('invoice_id');
            $t->unsignedBigInteger('connection_id')->nullable();
            $t->string('kind', 20); // package | proration | connection_fee | discount | late_fee | adjustment
            $t->date('period_start')->nullable();
            $t->date('period_end')->nullable();
            $t->string('description', 255);
            $t->unsignedInteger('qty')->default(1);
            $t->bigInteger('unit_minor')->default(0);
            $t->bigInteger('amount_minor');              // signed: discounts are negative
            $t->boolean('vat_applicable')->default(false);
            $t->json('meta')->nullable();
            $t->string('item_key', 80)->nullable();
            $t->dateTime('voided_at')->nullable();
            $t->string('active_item_key', 80)->nullable()->virtualAs('IF(voided_at IS NULL, item_key, NULL)');
            $t->unique('active_item_key');
            $t->index('invoice_id');
            $t->foreign('invoice_id')->references('id')->on('invoices');
        });

        $s->create('discounts', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('customer_id');
            $t->unsignedBigInteger('connection_id')->nullable();
            $t->string('type', 8);                 // fixed | percent
            $t->unsignedBigInteger('value');       // poisha, or basis points for percent
            $t->date('valid_from');
            $t->date('valid_to')->nullable();
            $t->string('reason', 255);
            $t->unsignedBigInteger('approved_by')->nullable();
            $t->boolean('is_active')->default(true);
            $t->dateTime('created_at');
            $t->index(['customer_id', 'is_active']);
        });

        $s->create('credit_notes', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('invoice_id');
            $t->bigInteger('amount_minor');
            $t->bigInteger('vat_minor')->default(0);
            $t->string('reason', 255);
            $t->unsignedBigInteger('journal_id')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->dateTime('created_at');
            $t->index('invoice_id');
            $t->foreign('invoice_id')->references('id')->on('invoices');
        });

        // Wallet money used against an invoice (separate from a payment's own allocations).
        $s->create('wallet_applications', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('customer_id');
            $t->unsignedBigInteger('invoice_id');
            $t->bigInteger('amount_minor');
            $t->unsignedBigInteger('journal_id')->nullable();
            $t->dateTime('reversed_at')->nullable();
            $t->dateTime('created_at');
            $t->index('invoice_id');
            $t->index('customer_id');
        });

        $s->create('revenue_schedule', function (Blueprint $t): void {
            $t->id();
            $t->string('source_type', 12); // invoice | recharge
            $t->unsignedBigInteger('source_id');
            $t->unsignedBigInteger('customer_id');
            $t->date('recognize_on');
            $t->bigInteger('amount_minor');   // gross subscription revenue to recognise
            $t->bigInteger('discount_minor')->default(0);
            $t->dateTime('recognized_at')->nullable();
            $t->dateTime('cancelled_at')->nullable();
            $t->unsignedBigInteger('journal_id')->nullable();
            $t->index(['recognize_on', 'recognized_at']);
            $t->index(['source_type', 'source_id']);
        });

        $s->create('recharges', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('connection_id');
            $t->unsignedBigInteger('customer_id');
            $t->unsignedBigInteger('package_id');
            $t->unsignedBigInteger('payment_id')->nullable();
            $t->date('period_start');
            $t->date('period_end');           // the new expires_on
            $t->date('previous_expires_on')->nullable();
            $t->unsignedTinyInteger('months')->default(1);
            $t->bigInteger('price_minor');
            $t->bigInteger('vat_minor')->default(0);
            $t->bigInteger('total_minor');
            $t->string('receipt_no', 40)->unique();
            $t->string('source', 10)->default('wallet'); // wallet | reseller | manual
            $t->unsignedBigInteger('journal_id')->nullable();
            $t->json('policy_snapshot')->nullable();
            $t->string('recharge_key', 60);
            $t->dateTime('reversed_at')->nullable();
            $t->string('active_recharge_key', 60)->nullable()->virtualAs('IF(reversed_at IS NULL, recharge_key, NULL)');
            $t->unique('active_recharge_key');
            $t->unsignedBigInteger('created_by')->nullable();
            $t->dateTime('created_at');
            $t->index('connection_id');
            $t->index('payment_id');
        });

        $s->create('billing_runs', function (Blueprint $t): void {
            $t->id();
            $t->string('run_key', 80)->unique();
            $t->string('kind', 30);
            $t->string('status', 12)->default('running'); // running | done | failed
            $t->dateTime('started_at');
            $t->dateTime('finished_at')->nullable();
            $t->json('stats')->nullable();
        });

        $s->create('teller_sessions', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('money_account_id');
            $t->bigInteger('opening_minor')->default(0);
            $t->bigInteger('expected_minor')->nullable();
            $t->bigInteger('counted_minor')->nullable();
            $t->bigInteger('difference_minor')->nullable();
            $t->string('status', 10)->default('open'); // open | closed
            $t->dateTime('opened_at');
            $t->dateTime('closed_at')->nullable();
            $t->string('note', 255)->nullable();
            $t->index(['user_id', 'status']);
            $t->index('money_account_id');
        });

        $s->create('payments', function (Blueprint $t): void {
            $t->id();
            $t->uuid('uuid')->unique();
            $t->string('receipt_no', 40)->unique();
            $t->unsignedBigInteger('customer_id');
            $t->bigInteger('amount_minor');                  // cash/mobile money received
            $t->string('method', 10);                        // cash | bkash | nagad | rocket | bank | card | wallet
            $t->string('channel', 12);                       // counter | collector | portal | gateway | sms_match | reseller | manual
            $t->unsignedBigInteger('money_account_id');
            $t->unsignedBigInteger('target_connection_id')->nullable();
            $t->string('trx_id', 60)->nullable();
            $t->string('sender_msisdn', 15)->nullable();
            $t->string('status', 12)->default('completed'); // pending | pending_verification | completed | failed | reversed
            $t->unsignedBigInteger('received_by')->nullable();
            $t->unsignedBigInteger('teller_session_id')->nullable();
            $t->string('idempotency_key', 80)->unique();
            $t->string('trx_key', 80)->nullable();           // "method:trx_id" while the payment is live; NULL once reversed
            $t->unique('trx_key');
            $t->dateTime('received_at');
            $t->date('business_date');
            $t->unsignedBigInteger('journal_id')->nullable();
            $t->bigInteger('deduction_minor')->default(0);
            $t->bigInteger('wallet_minor')->default(0);      // part that went to the customer's wallet
            $t->bigInteger('refunded_minor')->default(0);
            $t->unsignedBigInteger('reversed_by')->nullable();
            $t->string('reverse_reason', 255)->nullable();
            $t->string('notes', 255)->nullable();
            $t->timestamps();
            $t->index(['customer_id', 'status']);
            $t->index(['business_date', 'money_account_id']);
            $t->foreign('customer_id')->references('id')->on('customers');
        });

        $s->create('payment_allocations', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('payment_id');
            $t->unsignedBigInteger('invoice_id')->nullable();
            $t->string('target', 10); // invoice | wallet
            $t->bigInteger('amount_minor');
            $t->dateTime('reversed_at')->nullable();
            $t->index('payment_id');
            $t->index('invoice_id');
        });

        $s->create('payment_tax_deductions', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('payment_id');
            $t->string('kind', 4); // ait | vds
            $t->bigInteger('amount_minor');
            $t->string('certificate_no', 60)->nullable();
            $t->date('certificate_date')->nullable();
            $t->string('status', 20)->default('awaiting_certificate'); // awaiting_certificate | received | rejected
            $t->dateTime('received_at')->nullable();
            $t->index('payment_id');
        });

        $s->create('refunds', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('payment_id');
            $t->unsignedBigInteger('customer_id');
            $t->bigInteger('amount_minor');
            $t->unsignedBigInteger('money_account_id');
            $t->string('reason', 255);
            $t->unsignedBigInteger('approved_by')->nullable();
            $t->unsignedBigInteger('journal_id')->nullable();
            $t->dateTime('created_at');
            $t->index('payment_id');
        });

        $s->create('sms_forwarder_devices', function (Blueprint $t): void {
            $t->id();
            $t->string('name', 80);
            $t->unsignedBigInteger('money_account_id')->nullable();
            $t->string('token_hash', 64)->unique();
            $t->dateTime('last_seen_at')->nullable();
            $t->boolean('is_active')->default(true);
            $t->dateTime('created_at');
        });

        $s->create('incoming_payments', function (Blueprint $t): void {
            $t->id();
            $t->string('provider', 12);                  // bkash | nagad | rocket | bank
            $t->string('trx_id', 60);
            $t->bigInteger('amount_minor');
            $t->string('sender_msisdn', 15)->nullable();
            $t->dateTime('received_at');
            $t->json('raw')->nullable();
            $t->string('source', 20);                    // gateway_webhook | sms_forward | manual_entry | statement
            $t->string('status', 14)->default('unmatched'); // unmatched | auto_matched | manual_matched | applied | rejected | duplicate | conflict
            $t->unsignedBigInteger('money_account_id')->nullable();
            $t->bigInteger('balance_after_minor')->nullable();
            $t->string('chain_status', 8)->default('unknown'); // ok | broken | unknown
            $t->unsignedBigInteger('matched_customer_id')->nullable();
            $t->unsignedTinyInteger('match_confidence')->nullable();
            $t->string('match_reason', 120)->nullable();
            $t->unsignedBigInteger('payment_id')->nullable();
            $t->unsignedBigInteger('device_id')->nullable();
            $t->string('parser_version', 12)->nullable();
            $t->dateTime('verified_at')->nullable();
            $t->string('verification_source', 20)->nullable();
            $t->dateTime('created_at');
            $t->unique(['provider', 'trx_id']);
            $t->index(['status', 'received_at']);
        });

        $s->create('sms_templates', function (Blueprint $t): void {
            $t->id();
            $t->string('code', 40)->unique();
            $t->string('name', 80);
            $t->text('body');                   // Bangla by default, {placeholders}
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });

        $s->create('sms_messages', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('customer_id')->nullable();
            $t->string('to_msisdn', 15);
            $t->string('template_code', 40)->nullable();
            $t->text('body');
            $t->unsignedTinyInteger('segments')->default(1);
            $t->string('status', 16)->default('queued'); // queued | sent | failed | skipped_shadow | held
            $t->string('dedupe_key', 100)->nullable()->unique();
            $t->unsignedTinyInteger('attempts')->default(0);
            $t->string('last_error', 255)->nullable();
            $t->dateTime('send_after');
            $t->dateTime('sent_at')->nullable();
            $t->dateTime('created_at');
            $t->index(['status', 'send_after']);
            $t->index('customer_id');
        });

        $s->create('sms_credit_ledger', function (Blueprint $t): void {
            $t->id();
            $t->integer('delta');               // + top-up, - sent segments
            $t->string('reason', 60);
            $t->unsignedBigInteger('message_id')->nullable();
            $t->dateTime('created_at');
        });
    }

    public function down(): void
    {
        $s = Schema::connection('tenant');
        foreach (['sms_credit_ledger', 'sms_messages', 'sms_templates', 'incoming_payments', 'sms_forwarder_devices', 'refunds', 'payment_tax_deductions',
            'payment_allocations', 'payments', 'teller_sessions', 'billing_runs', 'recharges', 'revenue_schedule', 'wallet_applications', 'credit_notes',
            'invoice_items', 'discounts', 'invoices'] as $table) {
            $s->dropIfExists($table);
        }
        $s->table('connections', function (Blueprint $t): void {
            $t->dropColumn(['validity_anchor_day', 'valid_from']);
        });
    }
};
