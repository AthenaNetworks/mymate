<?php

namespace Tests\Support;

use Evenement\EventEmitter;
use Ratchet\RFC6455\Messaging\Frame;
use React\Socket\ConnectionInterface;
use React\Stream\WritableStreamInterface;

/**
 * In-memory stand-in for an agent's TCP connection to the hub - no sockets, no event loop.
 * `receive()` hands the hub bytes as if the agent had sent them; everything the hub writes back
 * is kept in `$written`. Closing behaves like react/socket: 'close' is emitted once, then nothing
 * more is delivered or written.
 */
class FakeAgentSocket extends EventEmitter implements ConnectionInterface
{
    /** Everything the hub wrote to this connection, in order. */
    public string $written = '';

    public bool $closed = false;

    /** The agent sends raw bytes (an HTTP request, or WebSocket frames). */
    public function receive(string $bytes): void
    {
        $this->emit('data', [$bytes]);
    }

    /** The agent sends one JSON message, framed and masked the way a WebSocket client must. */
    public function send(array $message): void
    {
        $this->receive(self::frame((string) json_encode($message)));
    }

    /** One masked client -> server WebSocket frame. */
    public static function frame(string $payload, int $opcode = Frame::OP_TEXT, bool $final = true): string
    {
        return (new Frame($payload, $final, $opcode))->maskPayload()->getContents();
    }

    public function write($data)
    {
        if ($this->closed) {
            return false;
        }
        $this->written .= $data;

        return true;
    }

    public function end($data = null)
    {
        if ($data !== null) {
            $this->write($data);
        }
        $this->close();
    }

    public function close()
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        $this->emit('close');
        $this->removeAllListeners();
    }

    public function isReadable()
    {
        return ! $this->closed;
    }

    public function isWritable()
    {
        return ! $this->closed;
    }

    public function pause() {}

    public function resume() {}

    public function pipe(WritableStreamInterface $dest, array $options = [])
    {
        return $dest;
    }

    public function getRemoteAddress()
    {
        return 'tcp://192.0.2.10:50000';
    }

    public function getLocalAddress()
    {
        return 'tcp://127.0.0.1:9091';
    }
}
