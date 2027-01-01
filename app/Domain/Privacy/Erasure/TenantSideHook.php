<?php

declare(strict_types=1);

namespace App\Domain\Privacy\Erasure;

/** A hook that works on things outside the database, whose names come from the bound company (search index, cache). */
interface TenantSideHook extends ErasureHook {}
