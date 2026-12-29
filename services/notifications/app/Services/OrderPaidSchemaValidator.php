<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\InvalidEventPayloadException;
use JsonException;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;

final readonly class OrderPaidSchemaValidator
{
    private Validator $validator;

    private string $schemaJson;

    public function __construct(?string $schemaPath = null)
    {
        $path = $schemaPath ?? base_path('schemas/order.paid.v1.schema.json');
        $contents = file_get_contents($path);
        if ($contents === false) {
            throw new InvalidEventPayloadException("Unable to read schema file at [{$path}].");
        }

        $this->schemaJson = $contents;
        $this->validator = new Validator;
    }

    /**
     * @return array{
     *     message_id: string,
     *     event_type: string,
     *     schema_version: int,
     *     occurred_at: string,
     *     tenant_id: int,
     *     data: array{
     *         order_id: int,
     *         order_number: string,
     *         event_id: int,
     *         customer_email: string,
     *         currency: string,
     *         total_minor: int,
     *         paid_at: string,
     *         item_count: int
     *     }
     * }
     */
    public function validate(string $rawJson): array
    {
        try {
            $decodedObject = json_decode($rawJson, false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new InvalidEventPayloadException("Malformed JSON payload: {$e->getMessage()}", 0, $e);
        }

        $result = $this->validator->validate($decodedObject, $this->schemaJson);

        if (! $result->isValid()) {
            $error = $result->error();
            $formatted = $error !== null ? (new ErrorFormatter)->formatFlat($error) : ['Schema validation failed'];
            throw new InvalidEventPayloadException('Invalid order.paid payload: '.implode('; ', $formatted));
        }

        /** @var array{
         *     message_id: string,
         *     event_type: string,
         *     schema_version: int,
         *     occurred_at: string,
         *     tenant_id: int,
         *     data: array{
         *         order_id: int,
         *         order_number: string,
         *         event_id: int,
         *         customer_email: string,
         *         currency: string,
         *         total_minor: int,
         *         paid_at: string,
         *         item_count: int
         *     }
         * } $decodedArray */
        $decodedArray = json_decode($rawJson, true, 512, JSON_THROW_ON_ERROR);

        return $decodedArray;
    }
}
