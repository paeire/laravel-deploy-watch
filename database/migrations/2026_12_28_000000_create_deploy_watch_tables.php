<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function getConnection(): ?string
    {
        return config('deploy-watch.connection');
    }

    public function up(): void
    {
        $schema = Schema::connection($this->getConnection());

        $schema->create('deploy_watch_deployments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('app', 100);
            $table->string('environment', 50);
            $table->string('version');
            $table->boolean('restarts_workers')->default(true);
            $table->string('status', 20);
            $table->uuid('rolls_back_id')->nullable();
            $table->char('join_key', 64)->nullable()->unique();
            $table->json('meta')->nullable();
            $table->unsignedBigInteger('started_at');
            $table->unsignedBigInteger('finished_at')->nullable();
            $table->index(['app', 'environment', 'started_at']);
        });

        $schema->create('deploy_watch_deployment_servers', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('deployment_id')->constrained('deploy_watch_deployments')->cascadeOnDelete();
            $table->string('server', 150);
            $table->string('status', 20);
            $table->string('failed_step')->nullable();
            $table->unsignedBigInteger('restart_requested_at')->nullable();
            $table->unsignedBigInteger('started_at');
            $table->unsignedBigInteger('finished_at')->nullable();
            $table->unique(['deployment_id', 'server']);
        });

        $schema->create('deploy_watch_processes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('app', 100);
            $table->string('environment', 50);
            $table->string('server', 150);
            $table->string('type', 30);
            $table->string('connection')->nullable();
            $table->text('name');
            $table->string('version')->nullable();
            $table->unsignedBigInteger('restart_signal')->nullable();
            $table->json('facts')->nullable();
            $table->unsignedBigInteger('started_at');
            $table->unsignedBigInteger('seen_at');
            $table->unsignedBigInteger('busy_since')->nullable();
            $table->unsignedBigInteger('busy_timeout')->nullable();
            $table->index(['app', 'environment', 'server']);
        });
    }

    public function down(): void
    {
        $schema = Schema::connection($this->getConnection());

        $schema->dropIfExists('deploy_watch_processes');
        $schema->dropIfExists('deploy_watch_deployment_servers');
        $schema->dropIfExists('deploy_watch_deployments');
    }
};
