<?php

declare(strict_types=1);

namespace Ada\Cli\Forge;

/**
 * The hosted repository the workspace pushes to, read once from its git remote: the forge tools act
 * on this one and no other, whatever the model asks.
 */
final readonly class Forge
{
    public function __construct(
        public ForgeType $type,
        public string $host,
        public string $repository,
        public string $remote,
        public string $binary,
    ) {
    }

    public function describe(): string
    {
        return \sprintf('%s %s (%s)', $this->type->label(), $this->repository, $this->remote);
    }
}
