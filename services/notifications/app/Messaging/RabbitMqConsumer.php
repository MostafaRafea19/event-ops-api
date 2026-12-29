<?php

declare(strict_types=1);

namespace App\Messaging;

use App\Actions\ProcessOrderPaidMessage;
use App\Exceptions\InvalidEventPayloadException;
use Illuminate\Support\Facades\Log;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Connection\AMQPSSLConnection;
use PhpAmqpLib\Connection\AMQPStreamConnection;
use PhpAmqpLib\Exception\AMQPTimeoutException;
use PhpAmqpLib\Message\AMQPMessage;
use PhpAmqpLib\Wire\AMQPTable;
use RuntimeException;
use Throwable;

final class RabbitMqConsumer
{
    public function __construct(
        private readonly ProcessOrderPaidMessage $processor,
        private readonly string $host,
        private readonly int $port,
        private readonly string $user,
        private readonly string $password,
        private readonly string $vhost,
        private readonly string $exchange,
        private readonly string $queue,
        private readonly string $routingKey,
        private readonly string $retryExchange,
        private readonly string $retryQueue,
        private readonly int $retryDelayMs,
        private readonly int $maxRetries,
        private readonly string $dlx,
        private readonly string $dlq,
        private readonly bool $declareTopologyOnConsume = true,
        private readonly bool $useTls = false,
        private readonly bool $tlsVerifyPeer = true,
    ) {}

    public function declareTopology(AMQPChannel $channel): void
    {
        $channel->exchange_declare($this->exchange, 'topic', false, true, false);
        $channel->queue_declare($this->queue, false, true, false, false);
        $channel->queue_bind($this->queue, $this->exchange, $this->routingKey);

        $channel->exchange_declare($this->retryExchange, 'direct', false, true, false);
        $channel->queue_declare($this->retryQueue, false, true, false, false, false, new AMQPTable([
            'x-message-ttl' => $this->retryDelayMs,
            'x-dead-letter-exchange' => '',
            'x-dead-letter-routing-key' => $this->queue,
        ]));
        $channel->queue_bind($this->retryQueue, $this->retryExchange, $this->retryQueue);

        $channel->exchange_declare($this->dlx, 'direct', false, true, false);
        $channel->queue_declare($this->dlq, false, true, false, false);
        $channel->queue_bind($this->dlq, $this->dlx, $this->dlq);
    }

    public function consume(?int $maxMessages = null, float $timeoutSeconds = 0.0): int
    {
        $connection = $this->useTls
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

        $consumeChannel = $connection->channel();
        $publishChannel = $connection->channel();
        $publishChannel->confirm_select();

        if ($this->declareTopologyOnConsume) {
            $this->declareTopology($consumeChannel);
        }
        $consumeChannel->basic_qos(0, 10, false);

        $handled = 0;

        $consumeChannel->basic_consume(
            queue: $this->queue,
            consumer_tag: '',
            no_local: false,
            no_ack: false,
            exclusive: false,
            nowait: false,
            callback: function (AMQPMessage $message) use ($publishChannel, &$handled): void {
                $this->handleDelivery($message, $publishChannel);
                $handled++;
            },
        );

        $deadline = $timeoutSeconds > 0.0 ? microtime(true) + $timeoutSeconds : null;

        try {
            while ($consumeChannel->is_consuming()) {
                if ($maxMessages !== null && $handled >= $maxMessages) {
                    break;
                }

                $waitTimeout = 1.0;
                if ($deadline !== null) {
                    $remaining = $deadline - microtime(true);
                    if ($remaining <= 0.0) {
                        break;
                    }
                    $waitTimeout = min(1.0, $remaining);
                }

                try {
                    $consumeChannel->wait(null, false, $waitTimeout);
                } catch (AMQPTimeoutException) {
                    if ($deadline !== null && microtime(true) >= $deadline) {
                        break;
                    }
                }
            }
        } finally {
            $publishChannel->close();
            $consumeChannel->close();
            $connection->close();
        }

        return $handled;
    }

    private function handleDelivery(AMQPMessage $message, AMQPChannel $publishChannel): void
    {
        try {
            $this->processor->handle($message->getBody());
            $message->ack();
        } catch (InvalidEventPayloadException $e) {
            Log::warning('Dead-lettering invalid order.paid message', [
                'reason' => $e->getMessage(),
            ]);

            $this->publishToQueue(
                $publishChannel,
                $this->dlx,
                $this->dlq,
                $message->getBody(),
                [
                    'x-retry-count' => $this->extractRetryCount($message),
                    'x-failure-reason' => $e->getMessage(),
                ],
            );

            $message->ack();
        } catch (Throwable $e) {
            $retryCount = $this->extractRetryCount($message);

            if ($retryCount < $this->maxRetries) {
                $nextRetry = $retryCount + 1;
                Log::warning('Requeueing order.paid message for retry', [
                    'retry_count' => $nextRetry,
                    'max_retries' => $this->maxRetries,
                    'error' => $e->getMessage(),
                ]);

                $this->publishToQueue(
                    $publishChannel,
                    $this->retryExchange,
                    $this->retryQueue,
                    $message->getBody(),
                    [
                        'x-retry-count' => $nextRetry,
                        'x-last-error' => $e->getMessage(),
                    ],
                );
            } else {
                Log::error('Dead-lettering order.paid message after max retries', [
                    'retry_count' => $retryCount,
                    'error' => $e->getMessage(),
                ]);

                $this->publishToQueue(
                    $publishChannel,
                    $this->dlx,
                    $this->dlq,
                    $message->getBody(),
                    [
                        'x-retry-count' => $retryCount,
                        'x-failure-reason' => $e->getMessage(),
                    ],
                );
            }

            $message->ack();
        }
    }

    /**
     * @param  array<string, int|string>  $headers
     */
    private function publishToQueue(
        AMQPChannel $publishChannel,
        string $exchange,
        string $routingKey,
        string $body,
        array $headers,
    ): void {
        $acked = false;
        $nacked = false;
        $returned = false;
        $returnReplyText = '';

        $publishChannel->set_ack_handler(static function () use (&$acked): void {
            $acked = true;
        });

        $publishChannel->set_nack_handler(static function () use (&$nacked): void {
            $nacked = true;
        });

        $publishChannel->set_return_listener(static function (
            int $replyCode,
            string $replyText,
        ) use (&$returned, &$returnReplyText): void {
            $returned = true;
            $returnReplyText = "{$replyCode} {$replyText}";
        });

        $outbound = new AMQPMessage($body, [
            'content_type' => 'application/json',
            'delivery_mode' => AMQPMessage::DELIVERY_MODE_PERSISTENT,
            'application_headers' => new AMQPTable($headers),
        ]);

        $publishChannel->basic_publish($outbound, $exchange, $routingKey, mandatory: true);
        $publishChannel->wait_for_pending_acks_returns(5.0);

        if ($returned) {
            throw new RuntimeException(
                "RabbitMQ returned unroutable message for [{$exchange}:{$routingKey}] ({$returnReplyText}).",
            );
        }

        if ($nacked || ! $acked) {
            throw new RuntimeException(
                "RabbitMQ did not confirm publish for [{$exchange}:{$routingKey}].",
            );
        }
    }

    private function extractRetryCount(AMQPMessage $message): int
    {
        if (! $message->has('application_headers')) {
            return 0;
        }

        $headers = $message->get('application_headers');
        if (! $headers instanceof AMQPTable) {
            return 0;
        }

        $data = $headers->getNativeData();
        $value = $data['x-retry-count'] ?? 0;

        return is_numeric($value) ? (int) $value : 0;
    }
}
