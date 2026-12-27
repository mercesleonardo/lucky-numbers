<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class () extends Migration {
    /**
     * Restaura os nomes de exibição que a importação trocava pelo identificador da API
     */
    public function up(): void
    {
        DB::table('lottery_games')->where('slug', 'megasena')->update(['name' => 'Mega-Sena']);
        DB::table('lottery_games')->where('slug', 'lotofacil')->update(['name' => 'Lotofácil']);
    }

    /**
     * Os nomes anteriores eram um defeito, então não há o que desfazer
     */
    public function down(): void
    {
        //
    }
};
