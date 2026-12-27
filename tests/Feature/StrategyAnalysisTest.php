<?php

use App\Models\{Contest, LotteryGame, NumberPopularity, Prize};
use App\Services\{BacktestService, NumberPopularityService};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Random\Engine\Xoshiro256StarStar;
use Random\Randomizer;

uses(RefreshDatabase::class);

/**
 * Cria concursos da Mega-Sena em que a quadra paga menos quanto mais dezenas populares são sorteadas
 */
function createContestsWithPopularNumbers(int $count, array $popularNumbers): void
{
    $randomizer    = new Randomizer(new Xoshiro256StarStar(42));
    $lotteryGameId = LotteryGame::where('slug', 'megasena')->value('id');

    foreach (range(1, $count) as $drawNumber) {
        $numbers = $randomizer->pickArrayKeys(array_flip(range(1, 60)), 6);
        $popular = count(array_intersect($numbers, $popularNumbers));

        $contest = Contest::factory()->create([
            'lottery_game_id' => $lotteryGameId,
            'draw_number'     => $drawNumber,
            'draw_date'       => '2020-01-01',
            'numbers'         => array_map(fn (int $number) => sprintf('%02d', $number), $numbers),
        ]);

        Prize::create([
            'contest_id'   => $contest->id,
            'tier'         => 3,
            'winners'      => 100,
            'prize_amount' => 1000 * exp(-0.3 * $popular + $randomizer->getFloat(-0.05, 0.05)),
        ]);
    }
}

it('finds the most played numbers from the prizes paid', function () {
    $popularNumbers = [3, 7, 13, 17, 21];
    createContestsWithPopularNumbers(400, $popularNumbers);

    $result = app(NumberPopularityService::class)->refresh('megasena');

    $ranking = collect($result['weights'])->sortDesc()->keys();

    expect($ranking->take(5)->sort()->values()->all())->toBe($popularNumbers)
        ->and($result['correlation'])->toBeGreaterThan(0.8)
        ->and($result['prize_ratio'])->toBeGreaterThan(1.2)
        ->and(app(NumberPopularityService::class)->getWeights('megasena'))->toHaveCount(60);
});

it('keeps saved weights when there are not enough contests', function () {
    NumberPopularity::create([
        'lottery_game_id' => LotteryGame::where('slug', 'megasena')->value('id'),
        'number'          => 13,
        'weight'          => 0.5,
    ]);

    expect(app(NumberPopularityService::class)->refresh('megasena'))->toBeNull()
        ->and(app(NumberPopularityService::class)->getWeights('megasena'))->toBe([13 => 0.5]);
});

it('updates weights without duplicating them when the command runs again', function () {
    createContestsWithPopularNumbers(200, [3, 7, 13]);

    $this->artisan('lottery:analyze-popularity megasena')->assertSuccessful();
    $this->artisan('lottery:analyze-popularity megasena')->assertSuccessful();

    expect(NumberPopularity::count())->toBe(60);
});

it('fails for unsupported games', function (string $command) {
    $this->artisan("{$command} lotomania")->assertFailed();
})->with(['lottery:analyze-popularity', 'lottery:backtest']);

it('reports that no strategy beats chance on random draws', function () {
    createContestsWithPopularNumbers(400, [3, 7, 13]);

    $result = app(BacktestService::class)->run('megasena', 100, 5, 1);

    expect($result['contests'])->toBe(100)
        ->and($result['expected_hits'])->toBe(0.6)
        ->and($result['expected_batch_rate'])->toEqualWithDelta(1 - (1 - 0.000430) ** 5, 0.0001)
        ->and(array_keys($result['strategies']))->toBe(BacktestService::STRATEGIES);

    foreach ($result['strategies'] as $stats) {
        expect(abs($stats['z_score']))->toBeLessThan(4);
    }

    expect(app(BacktestService::class)->run('megasena', 100, 5, 1))->toBe($result);
});

it('explains when there is not enough history to simulate', function () {
    createContestsWithPopularNumbers(10, [3]);

    $this->artisan('lottery:backtest megasena')
        ->expectsOutputToContain('Concursos insuficientes')
        ->assertFailed();
});
