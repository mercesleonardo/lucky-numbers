<?php

namespace App\Console\Commands;

use App\Services\{BacktestService, LotteryGameGeneratorService};
use Illuminate\Console\Command;
use InvalidArgumentException;

class BacktestStrategies extends Command
{
    /** Acima deste valor o resultado dificilmente é sorte, mesmo comparando várias estratégias */
    private const SIGNIFICANT_Z_SCORE = 3;

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'lottery:backtest
                            {game? : Jogo específico (ex: megasena); padrão: todos}
                            {--draws=1000 : Quantidade de concursos recentes simulados}
                            {--games=10 : Jogos apostados por concurso}
                            {--seed= : Semente para repetir a mesma simulação}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Compara estratégias de geração com o acaso em concursos passados';

    /**
     * Execute the console command.
     */
    public function handle(BacktestService $backtestService, LotteryGameGeneratorService $gameGeneratorService): int
    {
        $draws        = (int) $this->option('draws');
        $gamesPerDraw = (int) $this->option('games');
        $seed         = $this->option('seed');

        if ($draws < 2 || $gamesPerDraw < 1) {
            $this->error('❌ Use ao menos 2 em --draws e 1 em --games.');

            return Command::FAILURE;
        }

        $games = $this->argument('game') ? [$this->argument('game')] : $gameGeneratorService->getSupportedGames();

        try {
            foreach ($games as $game) {
                $result = $backtestService->run($game, $draws, $gamesPerDraw, $seed === null ? null : (int) $seed);

                $this->newLine();
                $this->info("🎲 {$game}: {$result['contests']} concursos, {$gamesPerDraw} jogos em cada");
                $this->table(
                    ['Estratégia', 'Acertos por jogo', 'Desvio (z)', 'Lotes com prêmio', 'Acertos x acaso'],
                    $this->rows($result)
                );
            }
        } catch (InvalidArgumentException $e) {
            $this->error('❌ ' . $e->getMessage());

            return Command::FAILURE;
        }

        $this->line('Lotes com prêmio: concursos em que ao menos um jogo foi premiado, em qualquer faixa.');

        return Command::SUCCESS;
    }

    /**
     * @return list<list<string>>
     */
    private function rows(array $result): array
    {
        $rows = [[
            'acaso (teórico)',
            $this->decimal($result['expected_hits'], 3),
            '-',
            $this->decimal($result['expected_batch_rate'] * 100, 2) . '%',
            '-',
        ]];

        foreach ($result['strategies'] as $strategy => $stats) {
            $rows[] = [
                $strategy,
                $this->decimal($stats['hits'], 3),
                $this->decimal($stats['z_score'], 2),
                $this->decimal($stats['batch_rate'] * 100, 2) . '%',
                match (true) {
                    $stats['z_score'] >= self::SIGNIFICANT_Z_SCORE  => 'melhor',
                    $stats['z_score'] <= -self::SIGNIFICANT_Z_SCORE => 'pior',
                    default                                         => 'igual',
                },
            ];
        }

        return $rows;
    }

    private function decimal(float $value, int $places): string
    {
        return number_format($value, $places, ',', '.');
    }
}
