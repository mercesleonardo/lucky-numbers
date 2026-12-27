<?php

namespace App\Services;

use App\Models\Contest;
use InvalidArgumentException;
use Random\Randomizer;

class LotteryGameGeneratorService
{
    // Configurações por jogo
    public const GAME_CONFIGS = [
        'megasena' => [
            'total_numbers' => 60,
            'pick_count'    => 6,
            'min_number'    => 1,
            'max_number'    => 60,
        ],
        'lotofacil' => [
            'total_numbers' => 25,
            'pick_count'    => 15,
            'min_number'    => 1,
            'max_number'    => 25,
        ],
        'quina' => [
            'total_numbers' => 80,
            'pick_count'    => 5,
            'min_number'    => 1,
            'max_number'    => 80,
        ],
    ];

    private const CANDIDATES_PER_GAME = 100;

    /**
     * Fração menos popular dos candidatos que segue para a escolha por diversidade.
     * Na Lotofácil o corte é mais folgado porque diversificar pesa mais no resultado do lote.
     */
    private const UNPOPULAR_SHARE = [
        'megasena'  => 0.25,
        'lotofacil' => 0.5,
        'quina'     => 0.25,
    ];

    public function __construct(
        private NumberPopularityService $popularityService,
        private Randomizer $randomizer = new Randomizer()
    ) {
    }

    /**
     * Gera jogos únicos, com dezenas pouco apostadas e diferentes entre si
     *
     * @return list<list<int>>
     */
    public function generateSmartGames(string $gameSlug, int $count = 1): array
    {
        if (!isset(self::GAME_CONFIGS[$gameSlug])) {
            throw new InvalidArgumentException("Jogo '{$gameSlug}' não suportado");
        }

        return $this->buildGames(
            $gameSlug,
            $count,
            $this->popularityService->getWeights($gameSlug),
            $this->getDrawnGames($gameSlug)
        );
    }

    /**
     * Monta o lote: para cada jogo, separa os candidatos menos populares e fica com o mais diferente dos já escolhidos
     *
     * @param  array<int, float>  $popularity  Peso por dezena; vazio desconsidera a popularidade
     * @param  array<string, true>  $drawnGames  Jogos já sorteados, indexados por gameKey()
     * @return list<list<int>>
     */
    public function buildGames(string $gameSlug, int $count, array $popularity = [], array $drawnGames = []): array
    {
        $config        = self::GAME_CONFIGS[$gameSlug];
        $shortlistSize = (int) ceil(self::CANDIDATES_PER_GAME * self::UNPOPULAR_SHARE[$gameSlug]);
        $unavailable   = $drawnGames;
        $pairUsage     = [];
        $games         = [];

        while (count($games) < $count) {
            $candidates = $this->drawCandidates($config, $unavailable);
            $shortlist  = $this->leastPopular($candidates, $popularity, $shortlistSize);
            $game       = $this->mostDiverse($shortlist, $pairUsage);

            $games[]                            = $game;
            $unavailable[$this->gameKey($game)] = true;

            foreach ($this->pairs($game) as $pair) {
                $pairUsage[$pair] = ($pairUsage[$pair] ?? 0) + 1;
            }
        }

        return $games;
    }

    /**
     * Identifica um jogo independentemente da ordem das dezenas
     *
     * @param  array<int, int|string>  $numbers
     */
    public function gameKey(array $numbers): string
    {
        $numbers = array_map('intval', $numbers);
        sort($numbers);

        return implode('-', $numbers);
    }

    /**
     * Sorteia candidatos distintos que ainda não foram usados nem premiados
     *
     * @param  array<string, true>  $unavailable
     * @return list<list<int>>
     */
    private function drawCandidates(array $config, array $unavailable): array
    {
        $numbers    = array_flip(range($config['min_number'], $config['max_number']));
        $candidates = [];

        while (count($candidates) < self::CANDIDATES_PER_GAME) {
            $game = $this->randomizer->pickArrayKeys($numbers, $config['pick_count']);
            $key  = $this->gameKey($game);

            if (!isset($unavailable[$key])) {
                $candidates[$key] = $game;
            }
        }

        return array_values($candidates);
    }

    /**
     * @param  list<list<int>>  $candidates
     * @param  array<int, float>  $popularity
     * @return list<list<int>>
     */
    private function leastPopular(array $candidates, array $popularity, int $limit): array
    {
        $scores = array_map(
            fn (array $game) => array_sum(array_map(fn (int $number) => $popularity[$number] ?? 0.0, $game)),
            $candidates
        );

        asort($scores);

        return array_map(
            fn (int $index) => $candidates[$index],
            array_slice(array_keys($scores), 0, $limit)
        );
    }

    /**
     * Escolhe o candidato que menos repete pares de dezenas do lote, com desempate aleatório
     *
     * @param  list<list<int>>  $candidates
     * @param  array<string, int>  $pairUsage
     * @return list<int>
     */
    private function mostDiverse(array $candidates, array $pairUsage): array
    {
        $candidates = $this->randomizer->shuffleArray($candidates);

        $repeatedPairs = array_map(
            fn (array $game) => array_sum(array_map(fn (string $pair) => $pairUsage[$pair] ?? 0, $this->pairs($game))),
            $candidates
        );

        return $candidates[array_search(min($repeatedPairs), $repeatedPairs, true)];
    }

    /**
     * @param  list<int>  $game  Dezenas em ordem crescente
     * @return list<string>
     */
    private function pairs(array $game): array
    {
        $pairs = [];

        foreach ($game as $position => $first) {
            foreach (array_slice($game, $position + 1) as $second) {
                $pairs[] = "{$first}-{$second}";
            }
        }

        return $pairs;
    }

    /**
     * @return array<string, true>
     */
    private function getDrawnGames(string $gameSlug): array
    {
        return Contest::whereRelation('lotteryGame', 'slug', $gameSlug)
            ->pluck('numbers')
            ->mapWithKeys(fn (array $numbers) => [$this->gameKey($numbers) => true])
            ->all();
    }

    /**
     * Valida se um jogo está dentro das regras
     */
    public function validateGame(string $gameSlug, array $numbers): array
    {
        if (!isset(self::GAME_CONFIGS[$gameSlug])) {
            return [
                'valid'  => false,
                'errors' => ["Jogo '{$gameSlug}' não suportado"],
            ];
        }

        $config = self::GAME_CONFIGS[$gameSlug];
        $errors = [];

        // Verifica quantidade de números
        if (count($numbers) !== $config['pick_count']) {
            $errors[] = "O jogo deve ter exatamente {$config['pick_count']} números";
        }

        // Verifica range dos números
        foreach ($numbers as $number) {
            if ($number < $config['min_number'] || $number > $config['max_number']) {
                $errors[] = "Números devem estar entre {$config['min_number']} e {$config['max_number']}";

                break;
            }
        }

        // Verifica números duplicados
        if (count($numbers) !== count(array_unique($numbers))) {
            $errors[] = "Não é permitido números duplicados";
        }

        return [
            'valid'  => empty($errors),
            'errors' => $errors,
        ];
    }

    /**
     * Retorna as configurações de um jogo
     */
    public function getGameConfig(string $gameSlug): ?array
    {
        return self::GAME_CONFIGS[$gameSlug] ?? null;
    }

    /**
     * Retorna todos os jogos suportados
     */
    public function getSupportedGames(): array
    {
        return array_keys(self::GAME_CONFIGS);
    }
}
