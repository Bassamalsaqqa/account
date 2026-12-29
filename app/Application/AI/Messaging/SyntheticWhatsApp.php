<?php

declare(strict_types=1);

namespace App\Application\AI\Messaging;

use LogicException;

/** Offline capture. There is deliberately no remote transport or fallback. */
class SyntheticWhatsApp
{
    /** @var list<array<string,mixed>> */
    public array $sent = [];

    /** @param array<string,string> $destination
     * @param array<string,mixed> $message
     * @return array{id:string,units:int} */
    public function deliver(array $destination, array $message): array
    {
        if (! MessagingChannel::enabled()) {
            throw new LogicException;
        }
        $id = 'synthetic.'.bin2hex(random_bytes(16));
        $this->sent[] = compact('destination', 'message', 'id');

        return ['id' => $id, 'units' => 1];
    }
}
