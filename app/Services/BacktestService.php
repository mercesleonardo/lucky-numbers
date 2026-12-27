<?php

namespace App\Services;

use App\Models\Contest;
use InvalidArgumentException;
use Random\Engine\Xoshiro256StarStar;
use Random\Randomizer;

/**
 * Simula estratégias em concursos passados, usando em cada um só o que já era conhecido, e compara com o acaso.
 *
 * Para testar uma estratégia nova, inclua o nome em STRATEGIES e o caso em pickGames().
 */
class BacktestService
{
    public const STRATEGIES = ['atual', 'aleatoria', 'quentes', 'frias', 'atrasadas'];

    /** Menor quantidade de acertos premiada em cada jogo */
    private const MINIMUM_PRIZE_HITS = [
        'megasena'  => 4,
        'lotofacil' => 11,
        'quina'     => 2,
    ];

    /** Concursos anteriores usados para definir dezenas quentes e frias */
    private const FREQUENCY_WINDOW = 50;

    /** Concursos reservados antes da simulação para as estratégias terem histórico */
    private const WARM_UP_CONTESTS = 300;

    public function __construct(
        private NumberPopularityService $popularityService
    ) {
    }

    /**
     * @return array{
     *     contests: int,
     *     expected_hits: float,
     *     expected_batch_rate: float,
     *     strategies: array<string, array{hits: float, z_score: float, batch_rate: float}>
     * }
     */
    public function run(string $gameSlug, int $draws, int $gamesPerDraw, ?int $seed = null): array
    {
        $config = LotteryGameGeneratorService::GAME_CONFIGS[$gameSlug]
            ?? throw new InvalidArgumentException("Jogo '{$gameSlug}' não suportado");

        $contests = Contest::whereRelation('lotteryGame', 'slug', $gameSlug)
            ->orderBy('draw_number')
            ->get(['draw_number', 'numbers']);

        $firstIndex = max(self::WARM_UP_CONTESTS, $contests->count() - $draws);

        if ($contests->count() - $firstIndex < 2) {
            throw new InvalidArgumentException(
                "Concursos insuficientes de {$gameSlug}: importe mais de " . self::WARM_UP_CONTESTS . ' para simular'
            );
        }

        $randomizer = new Randomizer(new Xoshiro256StarStar($seed));
        $generator  = new LotteryGameGeneratorService($this->popularityService, $randomizer);
        $popularity = $this->popularityService->calculateWeightsBefore($gameSlug, $contests[$firstIndex]->draw_number);
        $history    = $contests->map(fn (Contest $contest) => array_map('intval', $contest->numbers))->all();
        $drawnGames = [];

        foreach (array_slice($history, 0, $firstIndex) as $numbers) {
            $drawnGames[$generator->gameKey($numbers)] = true;
        }

        $batchHits      = array_fill_keys(self::STRATEGIES, []);
        $awardedBatches = array_fill_keys(self::STRATEGIES, 0);

        for ($index = $firstIndex; $index < count($history); $index++) {
            $known = array_slice($history, 0, $index);

            foreach (self::STRATEGIES as $strategy) {
                $games = $strategy === 'atual'
                    ? $generator->buildGames($gameSlug, $gamesPerDraw, $popularity, $drawnGames)
                    : $this->pickGames($strategy, $config, $known, $gamesPerDraw, $randomizer);

                $hits = array_map(fn (array $game) => count(array_intersect($game, $history[$index])), $games);

                $batchHits[$strategy][] = array_sum($hits) / $gamesPerDraw;
                $awardedBatches[$strategy] += max($hits) >= self::MINIMUM_PRIZE_HITS[$gameSlug] ? 1 : 0;
            }

            $drawnGames[$generator->gameKey($history[$index])] = true;
        }

        $simulated    = count($history) - $firstIndex;
        $expectedHits = $config['pick_count'] ** 2 / $config['total_numbers'];
        $strategies   = [];

        foreach (self::STRATEGIES as $strategy) {
            $strategies[$strategy] = [
                'hits'       => array_sum($batchHits[$strategy]) / $simulated,
                'z_score'    => $this->zScore($batchHits[$strategy], $expectedHits),
                'batch_rate' => $awardedBatches[$strategy] / $simulated,
            ];
        }

        return [
            'contests'            => $simulated,
            'expected_hits'       => $expectedHits,
            'expected_batch_rate' => 1 - (1 - $this->prizeProbability($gameSlug, $config)) ** $gamesPerDraw,
            'strategies'          => $strategies,
        ];
    }

    /**
     * @param  list<list<int>>  $known  Concursos anteriores, do mais antigo ao mais recente
     * @return list<list<int>>
     */
    private function pickGames(string $strategy, array $config, array $known, int $count, Randomizer $randomizer): array
    {
        $numbers = range($config['min_number'], $config['max_number']);

        $ranked = match ($strategy) {
            'aleatoria' => $numbers,
            'quentes'   => $this->rankByFrequency($numbers, $known, $randomizer),
            'frias'     => array_reverse($this->rankByFrequency($numbers, $known, $randomizer)),
            'atrasadas' => $this->rankByDelay($numbers, $known),
        };

        $poolSize = $strategy === 'aleatoria'
            ? $config['total_numbers']
            : $config['pick_count'] + intdiv($config['total_numbers'] - $config['pick_count'], 3);

        $pool = array_flip(array_slice($ranked, 0, $poolSize));

        return array_map(fn () => $randomizer->pickArrayKeys($pool, $config['pick_count']), range(1, $count));
    }

    /**
     * Ordena da dezena mais sorteada para a menos sorteada nos últimos concursos
     *
     * @param  list<int>  $numbers
     * @param  list<list<int>>  $known
     * @return list<int>
     */
    private function rankByFrequency(array $numbers, array $known, Randomizer $randomizer): array
    {
        $frequency = array_fill_keys($randomizer->shuffleArray($numbers), 0);

        foreach (array_slice($known, -self::FREQUENCY_WINDOW) as $contest) {
            foreach ($contest as $number) {
                $frequency[$number]++;
            }
        }

        arsort($frequency);

        return array_keys($frequency);
    }

    /**
     * Ordena da dezena há mais tempo sem sair para a mais recente
     *
     * @param  list<int>  $numbers
     * @param  list<list<int>>  $known
     * @return list<int>
     */
    private function rankByDelay(array $numbers, array $known): array
    {
        $recent = [];

        foreach (array_reverse($known) as $contest) {
            foreach ($contest as $number) {
                $recent[$number] ??= true;
            }

            if (count($recent) === count($numbers)) {
                break;
            }
        }

        return array_merge(array_diff($numbers, array_keys($recent)), array_reverse(array_keys($recent)));
    }

    /**
     * Distância entre a média observada e a esperada, em erros padrão
     *
     * @param  list<float>  $batchHits
     */
    private function zScore(array $batchHits, float $expected): float
    {
        $size     = count($batchHits);
        $mean     = array_sum($batchHits) / $size;
        $variance = array_sum(array_map(fn (float $hits) => ($hits - $mean) ** 2, $batchHits)) / ($size - 1);

        return $variance > 0 ? ($mean - $expected) / sqrt($variance / $size) : 0.0;
    }

    /**
     * Probabilidade de um jogo qualquer ser premiado (distribuição hipergeométrica)
     */
    private function prizeProbability(string $gameSlug, array $config): float
    {
        $picked      = $config['pick_count'];
        $total       = $config['total_numbers'];
        $probability = 0.0;

        for ($hits = self::MINIMUM_PRIZE_HITS[$gameSlug]; $hits <= $picked; $hits++) {
            $probability += $this->combinations($picked, $hits)
                * $this->combinations($total - $picked, $picked - $hits)
                / $this->combinations($total, $picked);
        }

        return $probability;
    }

    private function combinations(int $total, int $chosen): float
    {
        $result = 1.0;

        for ($step = 1; $step <= $chosen; $step++) {
            $result *= ($total - $chosen + $step) / $step;
        }

        return $result;
    }
}
