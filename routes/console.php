<?php

use Illuminate\Console\Scheduling\Event;
use Illuminate\Support\Facades\{Mail, Schedule};
use Illuminate\Support\Stringable;

// Envia o resultado por e-mail conforme a configuração, sem interferir na execução da tarefa
$emailResults = function (Event $event): void {
    $adminEmail = config('lottery.scheduling.admin_email');

    if (config('lottery.scheduling.email_on_failure')) {
        $event->emailOutputOnFailure($adminEmail);
    }

    if (config('lottery.scheduling.email_on_success')) {
        $event->onSuccessWithOutput(
            fn (Stringable $output) => Mail::raw(
                (string) $output,
                fn ($message) => $message->to($adminEmail)->subject("Tarefa concluída: {$event->description}")
            ),
            onlyIfOutputExists: true
        );
    }
};

// Agendamento de importações periódicas

// Importa os últimos resultados diariamente
Schedule::command('lottery:scheduled-import --type=latest')
    ->dailyAt(config('lottery.scheduling.daily_import_time'))
    ->name('daily-lottery-import')
    ->description('Importa os últimos resultados de todas as loterias')
    ->tap($emailResults)
    ->runInBackground();

// Preenche lacunas semanalmente
Schedule::command('lottery:scheduled-import --type=gap-fill --days=' . config('lottery.scheduling.gap_fill_days'))
    ->weekly()
    ->sundays()
    ->at(config('lottery.scheduling.weekly_gap_fill_time'))
    ->name('weekly-gap-fill')
    ->description('Preenche lacunas dos últimos dias')
    ->tap($emailResults)
    ->runInBackground();

// Importação específica para jogos populares
$popularGames = collect(config('lottery.scheduling.popular_games'))
    ->map(fn ($game) => "--games={$game}")
    ->implode(' ');

Schedule::command("lottery:scheduled-import --type=latest {$popularGames}")
    ->dailyAt(config('lottery.scheduling.midday_popular_time'))
    ->name('popular-games-midday')
    ->description('Importa jogos populares ao meio-dia')
    ->tap($emailResults)
    ->runInBackground();

// Importação geral completa diária às 22:00
Schedule::command('lottery:import --all --force')
    ->dailyAt('22:00')
    ->name('daily-complete-import')
    ->description('Importação geral completa de todos os jogos às 22:00')
    ->tap($emailResults)
    ->runInBackground();

// Atualiza semanalmente a popularidade das dezenas usada na geração de jogos
Schedule::command('lottery:analyze-popularity')
    ->weeklyOn(1, config('lottery.scheduling.popularity_analysis_time'))
    ->name('weekly-popularity-analysis')
    ->description('Recalcula as dezenas mais apostadas a partir dos prêmios pagos')
    ->runInBackground();
