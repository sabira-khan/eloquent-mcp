<?php

namespace SabiraKhan\EloquentMcp\Tests\Fixtures;

use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasTools;
use Laravel\Ai\Promptable;

class ShopAgent implements Agent, HasTools
{
    use Promptable;

    public function __construct(private readonly array $tools) {}

    public function instructions(): string
    {
        return 'Answer questions about the shop using the tools.';
    }

    public function tools(): iterable
    {
        return $this->tools;
    }
}
