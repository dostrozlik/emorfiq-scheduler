<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class() extends Migration {
    public function up(): void
    {
        Schema::create('scheduled_task_runs', static function (Blueprint $table): void {
            $table->id();
            // TaskId and RunOutcome values are ASCII; ascii_bin keeps the unique key as case-sensitive as TaskId.
            $table->string('task_id', 100)->charset('ascii')->collation('ascii_bin');
            $table->dateTime('slot');
            $table->string('host', 255);
            // Not an ENUM: a new outcome must not need a schema change on a large table.
            $table->string('outcome', 32)->charset('ascii')->collation('ascii_bin')->nullable();
            $table->text('error')->nullable();
            $table->dateTime('started_at', 6);
            $table->dateTime('finished_at', 6)->nullable();

            $table->unique(['task_id', 'slot'], 'scheduled_task_runs_task_slot_unique');
            // Time-bounded operator queries and history pruning.
            $table->index('slot', 'scheduled_task_runs_slot_index');
            $table->index(['outcome', 'slot'], 'scheduled_task_runs_outcome_slot_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('scheduled_task_runs');
    }
};
