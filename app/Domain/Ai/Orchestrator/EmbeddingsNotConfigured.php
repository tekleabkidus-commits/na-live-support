<?php

declare(strict_types=1);

namespace App\Domain\Ai\Orchestrator;

use RuntimeException;

/** This installation has no embeddings service (ADR 0087). Not an outage: there is nothing to wait for. */
final class EmbeddingsNotConfigured extends RuntimeException {}
