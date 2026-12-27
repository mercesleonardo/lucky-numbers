<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('number_popularities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lottery_game_id')->constrained('lottery_games')->onDelete('cascade');
            $table->unsignedTinyInteger('number'); // Dezena
            $table->double('weight'); // Quanto maior, mais apostada é a dezena
            $table->timestamps();

            $table->unique(['lottery_game_id', 'number']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('number_popularities');
    }
};
