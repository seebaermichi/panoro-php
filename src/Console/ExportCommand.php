<?php

namespace Panoro\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Panoro\Exceptions\PanoroRequestFailed;
use Panoro\PanoroClient;
use RuntimeException;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Fetches a period from Panoro as Markdown, for example for a local analysis next to the code.
 *
 * It works with PANORO_ENABLED=false too: that switches off the archive and the push only.
 */
class ExportCommand extends Command
{
    /**
     * The value of --output that means standard output.
     */
    private const STDOUT = '-';

    protected $signature = 'panoro:export
        {--from= : First day (Y-m-d). Default: 30 days up to the last day}
        {--to= : Last day (Y-m-d), yesterday at the latest. Default: yesterday}
        {--output= : File to write, or - for standard output. Default: a file in storage/app/panoro}';

    protected $description = 'Fetch the counters of a period from Panoro as Markdown';

    public function handle(PanoroClient $client): int
    {
        if (! $client->isConfigured()) {
            return $this->abort('PANORO_TOKEN or PANORO_URL is not set: nothing fetched.');
        }

        try {
            $export = $client->export($this->filledOption('from'), $this->filledOption('to'));
        } catch (PanoroRequestFailed $e) {
            return $this->abort("Export failed: {$e->getMessage()}.");
        }

        $path = $this->filledOption('output');

        if ($path === self::STDOUT) {
            $this->output->write($export['markdown'], false, OutputInterface::OUTPUT_RAW);

            return self::SUCCESS;
        }

        if ($path === null && $export['filename'] === null) {
            return $this->abort('Panoro sent no usable file name: nothing written. Name a file with --output.');
        }

        try {
            $path ??= $this->defaultPath($export['filename']);

            if (File::put($path, $export['markdown']) === false) {
                throw new RuntimeException("{$path} is not writable");
            }
        } catch (Throwable $e) {
            return $this->abort("The export could not be written: {$e->getMessage()}");
        }

        $this->line('Export written to '.OutputFormatter::escape($path));

        return self::SUCCESS;
    }

    /**
     * Laravel's own .gitignore keeps this folder out of the repository.
     */
    private function defaultPath(string $filename): string
    {
        $folder = storage_path('app/panoro');
        File::ensureDirectoryExists($folder);

        return $folder.'/'.$filename;
    }

    /**
     * An option's value, or null when it is absent or empty.
     */
    private function filledOption(string $name): ?string
    {
        $value = $this->option($name);

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * Report an error on the error output, so that a redirected standard output holds an export or nothing.
     */
    private function abort(string $message): int
    {
        $this->output->getErrorStyle()->writeln('<error>'.OutputFormatter::escape($message).'</error>');

        return self::FAILURE;
    }
}
