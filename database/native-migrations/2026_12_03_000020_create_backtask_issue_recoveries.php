<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up():void
    {
        Schema::create('backtask_issue_recoveries',function(Blueprint $table){
            $table->foreignUuid('issue_id')->primary()->constrained('issues')->cascadeOnDelete();
            $table->json('snapshot');
        });
    }
    public function down():void { Schema::dropIfExists('backtask_issue_recoveries'); }
};
