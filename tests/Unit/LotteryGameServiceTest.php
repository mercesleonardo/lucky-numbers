<?php

use App\Models\{Contest, LotteryGame, Prize};
use App\Services\LotteryGameService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    Http::preventStrayRequests();
});

it('can get available games', function () {
    $service = app(LotteryGameService::class);
    $games   = $service->getAvailableGames();

    expect($games)->toBeArray()
        ->and($games)->toContain('megasena', 'lotofacil', 'quina')
        ->and(count($games))->toBe(3);
});

it('returns error for invalid game name', function () {
    $service = app(LotteryGameService::class);

    $result = $service->importContest('invalidgame', 1);

    expect($result)->toBeArray()
        ->and($result['success'])->toBeFalse()
        ->and($result['error'])->toContain("Jogo 'invalidgame' não está disponível no banco de dados");
});

it('can import a specific contest successfully', function () {
    // Mock da resposta da API: precisa vir antes do service, que cria o cliente HTTP no construtor
    Http::fake([
        '*/megasena/1' => Http::response([
            'loteria'    => 'megasena',
            'concurso'   => 1,
            'data'       => '11/03/1996',
            'local'      => 'SÃO PAULO, SP',
            'dezenas'    => ['04', '05', '30', '33', '41', '52'],
            'premiacoes' => [
                [
                    'descricao'   => '6 acertos',
                    'ganhadores'  => 1,
                    'valorPremio' => 1700000.00,
                ],
            ],
        ]),
    ]);

    $result = app(LotteryGameService::class)->importContest('megasena', 1);

    expect($result)->toBeArray()
        ->and($result['success'])->toBeTrue()
        ->and($result['lottery_game'])->toBe('Mega-Sena')
        ->and($result['contest_number'])->toBe(1);

    // Verifica se o concurso foi criado no banco com os dados da API
    expect(Contest::count())->toBe(1);
    expect(Prize::count())->toBe(1);
    expect(Contest::first()->numbers)->toBe(['04', '05', '30', '33', '41', '52']);
    expect(LotteryGame::where('slug', 'megasena')->value('name'))->toBe('Mega-Sena');
});

it('links the contest to the existing lottery game', function () {
    Http::fake([
        '*/quina/1' => Http::response([
            'loteria'    => 'quina',
            'concurso'   => 1,
            'data'       => '13/03/1994',
            'local'      => 'SÃO PAULO, SP',
            'dezenas'    => ['05', '20', '35', '55', '75'],
            'premiacoes' => [
                [
                    'ganhadores'  => 0,
                    'valorPremio' => 0,
                ],
            ],
        ]),
    ]);

    $result = app(LotteryGameService::class)->importContest('quina', 1);

    expect($result['success'])->toBeTrue();

    $lotteryGame = LotteryGame::where('slug', 'quina')->first();

    // Os jogos são cadastrados pela migration, então a importação não deve criar outro
    expect(LotteryGame::count())->toBe(3)
        ->and($lotteryGame->name)->toBe('Quina')
        ->and($lotteryGame->contests()->pluck('draw_number')->all())->toBe([1]);
});

it('does not duplicate a contest imported twice', function () {
    Http::fake([
        '*/megasena/1' => Http::response([
            'loteria'    => 'megasena',
            'concurso'   => 1,
            'data'       => '11/03/1996',
            'local'      => 'SÃO PAULO, SP',
            'dezenas'    => ['04', '05', '30', '33', '41', '52'],
            'premiacoes' => [],
        ]),
    ]);

    $service = app(LotteryGameService::class);

    // Primeira importação
    $service->importContest('megasena', 1);

    // Segunda importação (mesmo concurso)
    $service->importContest('megasena', 1);

    // Deve ter apenas um registro
    expect(Contest::count())->toBe(1);
});
