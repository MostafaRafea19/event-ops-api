<?php

declare(strict_types=1);

namespace App\Modules\Integration\Publishers;

use App\Modules\Integration\Contracts\MessagePublisher;
use App\Modules\Integration\Exceptions\BrokerConnectionException;
use App\Modules\Integration\Models\OutboxMessage;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Connection\AMQPSSLConnection;
use PhpAmqpLib\Connection\AMQPStreamConnection;
use PhpAmqpLib\Exception\AMQPExceptionInterface;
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
        private readonly bool $useTls = false,
        private readonly bool $tlsVerifyPeer = true,
    ) {}

    public function publish(OutboxMessage $message): void
    {
        $channel = $this->channel();

        $acked = false;
        $nacked = false;
        $returned = false;
        $returnReplyText = '';

        $channel->set_ack_handler(static function () use (&$acked): void {
            $acked = true;
        });

        $channel->set_nack_handler(static function () use (&$nacked): void {
            $nacked = true;
        });

        $channel->set_return_listener(static function (
            int $replyCode,
            string $replyText,
        ) use (&$returned, &$returnReplyText): void {
            $returned = true;
            $returnReplyText = "{$replyCode} {$replyText}";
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
            $channel->basic_publish($amqpMessage, $this->exchange, $message->routing_key, mandatory: true);
            $channel->wait_for_pending_acks_returns($this->confirmTimeoutSeconds);
        } catch (AMQPExceptionInterface $e) {
            $this->disconnect();

            throw new BrokerConnectionException(
                "RabbitMQ connection error publishing message [{$message->message_id}]: {$e->getMessage()}",
                0,
                $e,
            );
        } catch (\Throwable $e) {
            $this->disconnect();

            throw new RuntimeException(
                "RabbitMQ publish failed for message [{$message->message_id}]: {$e->getMessage()}",
                0,
                $e,
            );
        }

        if ($returned) {
            throw new RuntimeException(
                "RabbitMQ returned unroutable message [{$message->message_id}] ({$returnReplyText}).",
            );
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
        try {
            if ($this->connection === null || ! $this->connection->isConnected()) {
                $this->connection = $this->useTls
                    ? new AMQPSSLConnection(
                        $this->host,
                        $this->port,
                        $this->user,
                        $this->password,
                        $this->vhost,
                        [
                            'verify_peer' => $this->tlsVerifyPeer,
                            'verify_peer_name' => $this->tlsVerifyPeer,
                        ],
                    )
                    : new AMQPStreamConnection(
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
        } catch (AMQPExceptionInterface $e) {
            $this->disconnect();

            throw new BrokerConnectionException("Unable to connect to RabbitMQ: {$e->getMessage()}", 0, $e);
        }

        return $this->channel;
    }
}
