<?php
declare(strict_types=1);

if (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    http_response_code(404);
    exit;
}

final class WorkerPool
{
    private array $running = [];

    public function __construct(
        private int $max,
        private string $php,
        private string $worker
    ) {
    }

    public function hasRoom(): bool
    {
        return count($this->running) < $this->max;
    }

    public function isRunning(string $kind, string $roundId): bool
    {
        return isset($this->running[$kind . ':' . $roundId]);
    }

    public function start(string $kind, string $roundId): bool
    {
        $key = $kind . ':' . $roundId;
        if (!$this->hasRoom() || isset($this->running[$key])) {
            return false;
        }
        $null = DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
        $process = proc_open(
            [$this->php, $this->worker, $kind, $roundId],
            [
                0 => ['file', $null, 'r'],
                1 => ['file', $null, 'a'],
                2 => ['file', $null, 'a'],
            ],
            $pipes,
            dirname($this->worker)
        );
        if (!is_resource($process)) {
            return false;
        }
        $this->running[$key] = $process;
        return true;
    }

    public function reap(): void
    {
        foreach ($this->running as $key => $process) {
            $status = proc_get_status($process);
            if (!empty($status['running'])) {
                continue;
            }
            proc_close($process);
            unset($this->running[$key]);
        }
    }
}
