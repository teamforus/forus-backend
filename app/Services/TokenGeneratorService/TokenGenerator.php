<?php

namespace App\Services\TokenGeneratorService;

use Random\RandomException;

class TokenGenerator
{
    /**
     * @throws RandomException
     * @return string
     */
    public function generatePin(): string
    {
        return (string) random_int(111111, 999999);
    }

    /**
     * @param $block_length
     * @param int $block_count
     * @return string
     */
    public function generate($block_length, $block_count = 1): string
    {
        return collect(range(0, $block_count - 1))->map(static function () use ($block_length) {
            return bin2hex(random_bytes((int) ($block_length / 2)));
        })->implode('-');
    }

    /**
     * @return string
     */
    public function address(): string
    {
        return '0x' . $this->generate(40);
    }
}
