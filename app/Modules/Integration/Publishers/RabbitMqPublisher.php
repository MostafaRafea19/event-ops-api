<?php

declare(strict_types=1);

namespace App\Modules\Integration\Publishers;

use App\Modules\Integration\Contracts\MessagePublisher;
use App\Modules\Integration\Models\OutboxMessage;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Connection\AMQPStreamConnection;
use PhpAmqpLib\Message\AMQPMessage;
use RuntimeException;

final class RabbitMqPublisher implements MessagePublisher
{
    private ?AMQPStreamConnection $connection = null;

    private ?AMQPChannel $channel = null;

    private bool $exchangeDeclared = false;

    public function __construct(
        private readonly string $host,
        private readonly int $port,
        private readonly string $user,
        private readonly string $password,
        private readonly string $vhost,
        private readonly string $exchange,
        private readonly float $confirmTimeoutSeconds = 5.0,
    ) {}

    public function publish(OutboxMessage $message): void
    {
        $channel = $this->channel();

        $acked = false;
        $nacked = false;

        $channel->set_ack_handler(static function () use (&$acked): void {
            $acked = true;
        });

        $channel->set_nack_handler(static function () use (&$nacked): void {
            $nacked = true;
        });

        $body = json_encode($message->payload, JSON_THROW_ON_ERROR);

        $amqpMessage = new AMQPMessage($body, [
            'content_type' => 'application/json',
            'delivery_mode' => AMQPMessage::DELIVERY_MODE_PERSISTENT,
            'message_id' => $message->message_id,
            'type' => $message->event_type,
            'timestamp' => $message->created_at->getTimestamp(),
        ]);

        try {
            $channel->basic_publish($amqpMessage, $this->exchange, $message->routing_key);
            $channel->wait_for_pending_acks_returns($this->confirmTimeoutSeconds);
        } catch (\Throwable $e) {
            $this->disconnect();

            throw new RuntimeException("RabbitMQ publish failed for message [{$message->message_id}]: {$e->getMessage()}", 0, $e);
        }

        if ($nacked || ! $acked) {
            $this->disconnect();

            throw new RuntimeException("RabbitMQ did not confirm message [{$message->message_id}].");
        }
    }

    public function disconnect(): void
    {
        if ($this->channel !== null) {
            try {
                $this->channel->close();
            } catch (\Throwable) {
                // Ignore close failures during cleanup.
            }
            $this->channel = null;
        }

        if ($this->connection !== null) {
            try {
                $this->connection->close();
            } catch (\Throwable) {
                // Ignore close failures during cleanup.
            }
            $this->connection = null;
        }

        $this->exchangeDeclared = false;
    }

    public function __destruct()
    {
        $this->disconnect();
    }

    private function channel(): AMQPChannel
    {
        if ($this->connection === null || ! $this->connection->isConnected()) {
            $this->connection = new AMQPStreamConnection(
                $this->host,
                $this->port,
                $this->user,
                $this->password,
                $this->vhost,
            );
            $this->channel = null;
            $this->exchangeDeclared = false;
        }

        if ($this->channel === null || ! $this->channel->is_open()) {
            $this->channel = $this->connection->channel();
            $this->channel->confirm_select();
            $this->exchangeDeclared = false;
        }

        if (! $this->exchangeDeclared) {
            $this->channel->exchange_declare($this->exchange, 'topic', false, true, false);
            $this->exchangeDeclared = true;
        }

        return $this->channel;
    }
}
