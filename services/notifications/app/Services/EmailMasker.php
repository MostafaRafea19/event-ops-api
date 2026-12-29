<?php

declare(strict_types=1);

namespace App\Services;

final readonly class EmailMasker
{
    public function mask(string $email): string
    {
        $parts = explode('@', trim($email), 2);
        if (count($parts) !== 2) {
            return '***';
        }

        [$local, $domain] = $parts;
        $length = strlen($local);

        if ($length <= 2) {
            return '***@'.$domain;
        }

        return $local[0].'***'.$local[$length - 1].'@'.$domain;
    }
}
