<?php

declare(strict_types=1);

/*
 * This file is part of the Ada application.
 *
 * (c) Loïc Sapone <loic@sapone.fr>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Mcp;

use App\Enum\PolicyDecision;
use App\Enum\ToolDisclosure;

/**
 * A remote peer that lends the current conversation a set of tools from an instantané, exposed
 * identically by App\Mcp\McpCatalog. Implemented by App\Entity\UserDevice (reached over the
 * Mercure reverse transport — see App\Mcp\Transport\ReverseTransport) and by
 * App\Entity\McpConnector (a remote HTTP server);
 * App\Mcp\McpConnectionFactory is the only place that branches on the concrete type to pick a
 * transport, and everything else (App\Mcp\McpCatalog, App\Mcp\McpToolNaming,
 * App\Ai\Toolbox\McpToolbox) reads only this interface.
 *
 * Deliberately carries no isAvailable(): a UserDevice needs a clock and an online-grace window
 * (see UserDevice::isAvailable()) — that check stays a concrete method, read by the one call site
 * (McpCatalog) that already knows which concrete type it is dealing with.
 *
 * @phpstan-type RemoteToolSnapshot array{name: string, title: ?string, description: ?string, input_schema: array<string, mixed>, read_only: ?bool}
 */
interface RemoteToolSourceInterface
{
    public function getId(): ?int;

    public function getSlug(): ?string;

    public function getLabel(): ?string;

    /** qualifies every tool name (`<prefix>_<slug>_<tool>`) and skill id (`<prefix>-<slug>`) */
    public function toolPrefix(): string;

    /**
     * @param RemoteToolSnapshot $tool
     *
     * DENY hides the tool from the model altogether (App\Mcp\McpCatalog never exposes it)
     */
    public function approvalFor(array $tool): PolicyDecision;

    /** full Iconify name shown next to the source's tool calls */
    public function icon(): string;

    /** one line for the skill catalog, and the skill body when the source gave no instructions */
    public function describe(): string;

    /**
     * ALWAYS when the source's tools are what the conversation is about (a device: no skill, its
     * tools are on the wire from the first round); SKILL when they are one capability among others
     * (a connector: a skill line, and the tools once it is read).
     */
    public function disclosure(): ToolDisclosure;

    /** @return list<RemoteToolSnapshot>|null */
    public function getToolsSnapshot(): ?array;

    public function getInstructions(): ?string;
}
