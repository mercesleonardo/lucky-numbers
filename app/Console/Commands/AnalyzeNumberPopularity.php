<?php

namespace App\Console\Commands;

use App\Services\{LotteryGameGeneratorService, NumberPopularityService};
use Illuminate\Console\Command;

class AnalyzeNumberPopularity extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'lottery:analyze-popularity
                            {game? : Jogo específico (ex: megasena); padrão: todos}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Calcula as dezenas mais apostadas a partir dos prêmios pagos, para a geração de jogos evitá-las';

    /**
     * Execute the console command.
     */
    public function handle(NumberPopularityService $popularityService, LotteryGameGeneratorService $gameGeneratorService): int
    {
        $supportedGames = $gameGeneratorService->getSupportedGames();
        $game           = $this->argument('game');

        if ($game && !in_array($game, $supportedGames)) {
            $this->error("❌ Jogo '{$game}' não suportado. Disponíveis: " . implode(', ', $supportedGames));

            return Command::FAILURE;
        }

        $rows = [];

        foreach ($game ? [$game] : $supportedGames as $gameSlug) {
            $result = $popularityService->refresh($gameSlug);

            if (!$result) {
                $this->warn("⚠️ {$gameSlug}: são necessários ao menos " . NumberPopularityService::MINIMUM_CONTESTS . ' concursos com prêmios. Nada foi alterado.');

                continue;
            }

            $ranking = collect($result['weights'])->sort()->keys();

            $rows[] = [
                $gameSlug,
                $result['contests'],
                $ranking->take(-6)->reverse()->implode(', '),
                $ranking->take(6)->implode(', '),
                number_format($result['correlation'], 2, ',', '.'),
                number_format($result['prize_ratio'], 2, ',', '.') . 'x',
            ];
        }

        if ($rows) {
            $this->table(['Jogo', 'Concursos', 'Mais apostadas', 'Menos apostadas', 'Correlação', 'Prêmio'], $rows);
            $this->line('Correlação: entre a popularidade prevista e a real nos 30% de concursos mais recentes, fora do treino.');
            $this->line('Prêmio: quanto pagaram a mais, nesses concursos, os 25% menos populares em relação aos 25% mais populares.');
        }

        return count($rows) > 0 ? Command::SUCCESS : Command::FAILURE;
    }
}
