<?php

namespace App\Services;

use App\Models\{Contest, LotteryGame, NumberPopularity};
use Illuminate\Support\Collection;
use InvalidArgumentException;

/**
 * Estima quais dezenas são mais apostadas a partir do prêmio pago por ganhador.
 *
 * O prêmio de cada faixa é rateado: quando saem dezenas populares há mais ganhadores
 * e o valor individual cai. Isso não altera a chance de acerto, só o valor recebido.
 */
class NumberPopularityService
{
    public const MINIMUM_CONTESTS = 200;

    /** Faixa de prêmio rateado com mais ganhadores em cada jogo */
    private const SIGNAL_TIERS = [
        'megasena'  => 3, // quadra
        'lotofacil' => 2, // 14 acertos
        'quina'     => 3, // terno
    ];

    /** Concursos vizinhos, de cada lado, usados para descontar inflação e mudanças de preço */
    private const TREND_WINDOW = 25;

    private const REGULARIZATION = 5.0;

    private const TRAINING_SHARE = 0.7;

    /** Antes do Plano Real os prêmios estão em outra moeda */
    private const FIRST_DRAW_DATE = '1994-07-01';

    /**
     * Recalcula e salva a popularidade das dezenas de um jogo
     *
     * @return array{contests: int, correlation: float, prize_ratio: float, weights: array<int, float>}|null null quando não há concursos suficientes
     */
    public function refresh(string $gameSlug): ?array
    {
        $contests = $this->loadContests($gameSlug);

        if ($contests->count() < self::MINIMUM_CONTESTS) {
            return null;
        }

        $weights       = $this->estimateWeights($gameSlug, $contests);
        $lotteryGameId = LotteryGame::where('slug', $gameSlug)->value('id');

        NumberPopularity::upsert(
            collect($weights)->map(fn (float $weight, int $number) => [
                'lottery_game_id' => $lotteryGameId,
                'number'          => $number,
                'weight'          => $weight,
            ])->values()->all(),
            ['lottery_game_id', 'number'],
            ['weight']
        );

        return [
            'contests' => $contests->count(),
            ...$this->validateOutOfSample($gameSlug, $contests),
            'weights' => $weights,
        ];
    }

    /**
     * Retorna os pesos salvos, ou vazio se a popularidade ainda não foi calculada
     *
     * @return array<int, float>
     */
    public function getWeights(string $gameSlug): array
    {
        return NumberPopularity::whereRelation('lotteryGame', 'slug', $gameSlug)
            ->pluck('weight', 'number')
            ->all();
    }

    /**
     * Calcula os pesos usando apenas concursos anteriores ao informado, sem salvar
     *
     * @return array<int, float>
     */
    public function calculateWeightsBefore(string $gameSlug, int $drawNumber): array
    {
        $contests = $this->loadContests($gameSlug, $drawNumber);

        return $contests->count() < self::MINIMUM_CONTESTS ? [] : $this->estimateWeights($gameSlug, $contests);
    }

    /**
     * Treina nos concursos mais antigos e mede a previsão nos mais recentes
     *
     * @param  Collection<int, array{numbers: list<int>, signal: float}>  $contests
     * @return array{correlation: float, prize_ratio: float}
     */
    private function validateOutOfSample(string $gameSlug, Collection $contests): array
    {
        $trainingSize = (int) ($contests->count() * self::TRAINING_SHARE);
        $weights      = $this->estimateWeights($gameSlug, $contests->take($trainingSize));

        $results = $contests->skip($trainingSize)
            ->map(fn (array $contest) => [
                'predicted' => array_sum(array_map(fn (int $number) => $weights[$number], $contest['numbers'])),
                'actual'    => $contest['signal'],
            ])
            ->sortBy('predicted')
            ->values();

        $quarter      = intdiv($results->count(), 4);
        $leastPopular = $results->take($quarter)->avg('actual');
        $mostPopular  = $results->take(-$quarter)->avg('actual');

        return [
            'correlation' => $this->correlation($results->pluck('predicted')->all(), $results->pluck('actual')->all()),
            'prize_ratio' => exp($mostPopular - $leastPopular),
        ];
    }

    /**
     * Carrega os concursos com o sinal de popularidade: quanto o prêmio ficou abaixo do normal da época
     *
     * @return Collection<int, array{numbers: list<int>, signal: float}>
     */
    private function loadContests(string $gameSlug, ?int $beforeDraw = null): Collection
    {
        if (!isset(self::SIGNAL_TIERS[$gameSlug])) {
            throw new InvalidArgumentException("Jogo '{$gameSlug}' não suportado");
        }

        $contests = Contest::whereRelation('lotteryGame', 'slug', $gameSlug)
            ->join('prizes', 'prizes.contest_id', '=', 'contests.id')
            ->where('prizes.tier', self::SIGNAL_TIERS[$gameSlug])
            ->where('prizes.winners', '>', 0)
            ->where('prizes.prize_amount', '>', 0)
            ->where('contests.draw_date', '>=', self::FIRST_DRAW_DATE)
            ->when($beforeDraw, fn ($query) => $query->where('contests.draw_number', '<', $beforeDraw))
            ->orderBy('contests.draw_number')
            ->get(['contests.numbers', 'prizes.prize_amount']);

        $prizes = $contests->map(fn (Contest $contest) => log((float) $contest->prize_amount))->all();

        return $contests->map(fn (Contest $contest, int $index) => [
            'numbers' => array_map('intval', $contest->numbers),
            'signal'  => $this->localMedian($prizes, $index) - $prizes[$index],
        ]);
    }

    /**
     * @param  list<float>  $values
     */
    private function localMedian(array $values, int $index): float
    {
        $start  = max(0, $index - self::TREND_WINDOW);
        $window = array_slice($values, $start, $index + self::TREND_WINDOW + 1 - $start);
        sort($window);

        return $window[intdiv(count($window), 2)];
    }

    /**
     * Regressão ridge do sinal sobre a presença de cada dezena no concurso
     *
     * @param  Collection<int, array{numbers: list<int>, signal: float}>  $contests
     * @return array<int, float> Peso por dezena
     */
    private function estimateWeights(string $gameSlug, Collection $contests): array
    {
        $config  = LotteryGameGeneratorService::GAME_CONFIGS[$gameSlug];
        $numbers = range($config['min_number'], $config['max_number']);
        $share   = $config['pick_count'] / $config['total_numbers'];

        $drawn  = array_fill_keys($numbers, 0);
        $target = array_fill_keys($numbers, -$share * $contests->sum('signal'));
        $matrix = array_fill_keys($numbers, array_fill_keys($numbers, 0));

        foreach ($contests as $contest) {
            foreach ($contest['numbers'] as $number) {
                $drawn[$number]++;
                $target[$number] += $contest['signal'];

                foreach ($contest['numbers'] as $other) {
                    $matrix[$number][$other]++;
                }
            }
        }

        foreach ($numbers as $row) {
            foreach ($numbers as $column) {
                $matrix[$row][$column] += $share * ($share * $contests->count() - $drawn[$row] - $drawn[$column]);
            }

            $matrix[$row][$row] += self::REGULARIZATION;
        }

        return $this->solveLinearSystem($matrix, $target);
    }

    /**
     * Eliminação de Gauss para matriz simétrica positiva definida, que dispensa pivoteamento
     *
     * @param  array<int, array<int, float>>  $matrix
     * @param  array<int, float>  $target
     * @return array<int, float>
     */
    private function solveLinearSystem(array $matrix, array $target): array
    {
        $keys = array_keys($target);

        foreach ($keys as $position => $pivot) {
            foreach (array_slice($keys, $position + 1) as $row) {
                $factor = $matrix[$row][$pivot] / $matrix[$pivot][$pivot];

                foreach (array_slice($keys, $position) as $column) {
                    $matrix[$row][$column] -= $factor * $matrix[$pivot][$column];
                }

                $target[$row] -= $factor * $target[$pivot];
            }
        }

        $solution = [];

        foreach (array_reverse($keys) as $row) {
            $known = 0.0;

            foreach ($solution as $column => $value) {
                $known += $matrix[$row][$column] * $value;
            }

            $solution[$row] = ($target[$row] - $known) / $matrix[$row][$row];
        }

        ksort($solution);

        return $solution;
    }

    /**
     * @param  list<float>  $first
     * @param  list<float>  $second
     */
    private function correlation(array $first, array $second): float
    {
        $firstMean      = array_sum($first) / count($first);
        $secondMean     = array_sum($second) / count($second);
        $covariance     = 0.0;
        $firstVariance  = 0.0;
        $secondVariance = 0.0;

        foreach ($first as $index => $value) {
            $covariance += ($value - $firstMean) * ($second[$index] - $secondMean);
            $firstVariance += ($value - $firstMean) ** 2;
            $secondVariance += ($second[$index] - $secondMean) ** 2;
        }

        $scale = sqrt($firstVariance * $secondVariance);

        return $scale > 0 ? $covariance / $scale : 0.0;
    }
}
