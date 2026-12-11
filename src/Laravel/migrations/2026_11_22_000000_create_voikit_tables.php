<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The Voikit worker's state, outbox and live-question nonces
 * (Voikit\Store\PdoStore).
 */
class CreateVoikitTables extends Migration
{
    private function p(): string
    {
        return (string) config('voikit.table_prefix', 'voikit_');
    }

    public function up()
    {
        $c = config('voikit.connection');

        if (!Schema::connection($c)->hasTable($this->p() . 'state')) {
            Schema::connection($c)->create($this->p() . 'state', function (Blueprint $t) {
                $t->string('k', 120)->primary();
                $t->longText('v')->nullable();
                $t->integer('expires_at')->nullable();
                $t->integer('updated_at')->default(0);
            });
        }

        if (!Schema::connection($c)->hasTable($this->p() . 'outbox')) {
            Schema::connection($c)->create($this->p() . 'outbox', function (Blueprint $t) {
                $t->bigIncrements('id');
                $t->string('kind', 20);
                $t->string('ref', 120);
                $t->longText('payload')->nullable();
                $t->integer('seq')->default(1);
                $t->integer('attempts')->default(0);
                $t->integer('next_at')->default(0);
                $t->string('last_error', 255)->nullable();
                $t->integer('created_at')->default(0);
                $t->unique(['kind', 'ref'], $this->p() . 'outbox_kind_ref');
                $t->index(['kind', 'next_at'], $this->p() . 'outbox_due');
            });
        }

        if (!Schema::connection($c)->hasTable($this->p() . 'seen')) {
            Schema::connection($c)->create($this->p() . 'seen', function (Blueprint $t) {
                $t->string('nonce', 64)->primary();
                $t->integer('expires_at');
                $t->index('expires_at', $this->p() . 'seen_expires');
            });
        }
    }

    public function down()
    {
        $c = config('voikit.connection');
        foreach (['seen', 'outbox', 'state'] as $name) {
            Schema::connection($c)->dropIfExists($this->p() . $name);
        }
    }
}
