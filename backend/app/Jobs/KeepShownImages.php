<?php

namespace App\Jobs;

use App\Services\Images\ImageBank;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Keeps in the bank the images a customer was shown, after answering them.
 */
class KeepShownImages implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 120;

    /**
     * @param  list<string>  $keys  in the order they were shown
     */
    public function __construct(
        public string $query,
        public string $type,
        public array $keys,
    ) {}

    public function handle(ImageBank $bank): void
    {
        $bank->keepShown($this->query, $this->type, $this->keys);
    }
}
