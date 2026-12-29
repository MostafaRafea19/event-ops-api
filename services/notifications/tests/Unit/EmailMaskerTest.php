<?php

declare(strict_types=1);

use App\Services\EmailMasker;

it('masks customer emails while preserving domain and first/last local characters', function (string $email, string $expected): void {
    expect((new EmailMasker)->mask($email))->toBe($expected);
})->with([
    'standard email' => ['buyer@example.com', 'b***r@example.com'],
    'three char local part' => ['amy@example.com', 'a***y@example.com'],
    'two char local part' => ['ab@example.com', '***@example.com'],
    'one char local part' => ['a@example.com', '***@example.com'],
    'invalid no at sign' => ['not-an-email', '***'],
]);
