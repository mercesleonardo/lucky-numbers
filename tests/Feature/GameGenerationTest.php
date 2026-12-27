<?php

use App\Models\{Contest, LotteryGame, NumberPopularity};
use App\Services\{LotteryGameGeneratorService, NumberPopularityService};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Random\Engine\Xoshiro256StarStar;
use Random\Randomizer;

uses(RefreshDatabase::class);

function seededGenerator(int $seed): LotteryGameGeneratorService
{
    return new LotteryGameGeneratorService(
        app(NumberPopularityService::class),
        new Randomizer(new Xoshiro256StarStar($seed))
    );
}

it('generates valid and unique games', function (string $gameSlug) {
    $generator = app(LotteryGameGeneratorService::class);
    $games     = $generator->generateSmartGames($gameSlug, 100);

    expect($games)->toHaveCount(100)
        ->and(array_unique(array_map($generator->gameKey(...), $games)))->toHaveCount(100);

    foreach ($games as $game) {
        $sorted = $game;
        sort($sorted);

        expect($generator->validateGame($gameSlug, $game)['valid'])->toBeTrue()
            ->and($game)->toBe($sorted);
    }
})->with(['megasena', 'lotofacil', 'quina']);

it('rejects unsupported games', function () {
    app(LotteryGameGeneratorService::class)->generateSmartGames('lotomania');
})->throws(InvalidArgumentException::class);

it('never returns a combination that was already drawn', function () {
    $firstGame = seededGenerator(7)->generateSmartGames('megasena')[0];

    expect(seededGenerator(7)->generateSmartGames('megasena')[0])->toBe($firstGame);

    Contest::factory()->create([
        'lottery_game_id' => LotteryGame::where('slug', 'megasena')->value('id'),
        'numbers'         => array_map(fn (int $number) => sprintf('%02d', $number), array_reverse($firstGame)),
    ]);

    expect(seededGenerator(7)->generateSmartGames('megasena')[0])->not->toBe($firstGame);
});

it('prefers numbers with lower popularity', function () {
    $lotteryGameId = LotteryGame::where('slug', 'megasena')->value('id');

    foreach (range(1, 60) as $number) {
        NumberPopularity::create([
            'lottery_game_id' => $lotteryGameId,
            'number'          => $number,
            'weight'          => $number <= 30 ? 1 : -1,
        ]);
    }

    $numbers = array_merge(...app(LotteryGameGeneratorService::class)->generateSmartGames('megasena', 50));
    $popular = count(array_filter($numbers, fn (int $number) => $number <= 30));

    expect($popular / count($numbers))->toBeLessThan(0.35);
});

it('repeats fewer pairs of numbers than random batches', function () {
    $repeatedPairs = function (array $games): int {
        $repeated = 0;

        foreach ($games as $index => $game) {
            foreach (array_slice($games, $index + 1) as $other) {
                $shared = count(array_intersect($game, $other));
                $repeated += $shared * ($shared - 1) / 2;
            }
        }

        return $repeated;
    };

    $randomizer  = new Randomizer(new Xoshiro256StarStar(1));
    $randomGames = array_map(
        fn () => $randomizer->pickArrayKeys(array_flip(range(1, 25)), 15),
        range(1, 10)
    );

    expect($repeatedPairs(seededGenerator(1)->buildGames('lotofacil', 10)))
        ->toBeLessThan($repeatedPairs($randomGames));
});

it('generates games through the api', function () {
    $this->postJson('/api/games/generate/quina', ['count' => 3])
        ->assertSuccessful()
        ->assertJsonCount(3, 'games')
        ->assertJsonPath('session_stats.generated_today', 3);
});

it('does not promise better odds in the info endpoint', function () {
    $this->getJson('/api/games/info')
        ->assertSuccessful()
        ->assertJsonMissingPath('rules.max_overlap')
        ->assertJsonStructure(['rules' => ['smart_generation', 'diversity', 'uniqueness', 'disclaimer', 'session_limit']]);
});

it('shows the display name of each game in the info endpoint', function () {
    $this->getJson('/api/games/info')
        ->assertJsonPath('supported_games.megasena.name', 'Mega-Sena')
        ->assertJsonPath('supported_games.lotofacil.name', 'Lotofácil')
        ->assertJsonPath('supported_games.quina.name', 'Quina');
});
