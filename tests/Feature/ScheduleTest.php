<?php

use Illuminate\Console\Scheduling\{Event, Schedule};
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;

/**
 * Recarrega as tarefas agendadas com as opções de e-mail informadas
 *
 * @return Collection<int, Event>
 */
function scheduledImports(bool $emailOnFailure, bool $emailOnSuccess): Collection
{
    config([
        'lottery.scheduling.email_on_failure' => $emailOnFailure,
        'lottery.scheduling.email_on_success' => $emailOnSuccess,
        'lottery.scheduling.admin_email'      => 'admin@example.com',
    ]);

    app()->instance(Schedule::class, new Schedule());
    Illuminate\Support\Facades\Schedule::clearResolvedInstances();

    require base_path('routes/console.php');

    return collect(app(Schedule::class)->events())
        ->filter(fn (Event $event) => str_contains($event->command, 'import'));
}

dataset('email options', [
    'both'         => [true, true],
    'only failure' => [true, false],
    'only success' => [false, true],
    'none'         => [false, false],
]);

it('runs every import regardless of the email options', function (bool $emailOnFailure, bool $emailOnSuccess) {
    $imports = scheduledImports($emailOnFailure, $emailOnSuccess);

    expect($imports)->toHaveCount(4)
        ->and($imports->every(fn (Event $event) => $event->filtersPass(app())))->toBeTrue();
})->with('email options');

it('emails only the results that were asked for', function (bool $emailOnFailure, bool $emailOnSuccess) {
    $outputFile = tempnam(sys_get_temp_dir(), 'schedule');
    file_put_contents($outputFile, 'Resumo da importação');

    foreach (scheduledImports($emailOnFailure, $emailOnSuccess) as $event) {
        foreach ([0 => $emailOnSuccess, 1 => $emailOnFailure] as $exitCode => $shouldEmail) {
            Mail::mailer()->getSymfonyTransport()->flush();

            $event->output   = $outputFile;
            $event->exitCode = $exitCode;
            $event->callAfterCallbacks(app());

            $messages = Mail::mailer()->getSymfonyTransport()->messages();

            expect($messages)->toHaveCount($shouldEmail ? 1 : 0);

            if ($shouldEmail) {
                expect($messages[0]->getOriginalMessage()->getTo()[0]->getAddress())->toBe('admin@example.com')
                    ->and($messages[0]->getOriginalMessage()->getTextBody())->toContain('Resumo da importação');
            }
        }
    }

    unlink($outputFile);
})->with('email options');
