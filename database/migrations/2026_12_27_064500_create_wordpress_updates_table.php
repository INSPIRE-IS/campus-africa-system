<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateWordpressUpdatesTable extends Migration
{
    public function up()
    {
        Schema::create('wordpress_updates', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('endpoint');
            $table->string('post_type', 24);
            $table->unsignedBigInteger('post_id');
            $table->string('slug');
            $table->string('field', 64);
            $table->string('campaign_key', 64)->nullable();
            $table->string('source', 32);
            $table->string('actor');
            $table->string('restore_actor')->nullable();
            $table->string('status', 24);
            // Store scalar JSON, not a string cast: null, "", "0", 0 and false differ.
            $table->longText('before_value');
            $table->longText('requested_value');
            $table->longText('after_value')->nullable();
            $table->unsignedBigInteger('restore_of')->nullable()->index();
            $table->dateTime('apply_at')->nullable();
            $table->dateTime('restore_at')->nullable();
            $table->dateTime('attempted_at')->nullable();
            $table->dateTime('confirmed_at')->nullable();
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->string('error')->nullable();
            $table->timestamps();
            $table->index(['status', 'apply_at']);
            $table->index(['status', 'restore_at']);
            $table->index(['post_type', 'post_id', 'field']);
            $table->index('campaign_key');
        });
    }

    public function down()
    {
        if (\Illuminate\Support\Facades\DB::table('wordpress_updates')->exists()) {
            throw new RuntimeException('Preserve the WordPress audit history and outstanding restores.');
        }
        Schema::dropIfExists('wordpress_updates');
    }
}
