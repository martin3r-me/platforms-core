<?php

namespace Platform\Core\Services;

use RuntimeException;

/**
 * Signalisiert, dass ein Tool keinen dry_run-Probelauf unterstützt (fail-closed):
 * weder DryRunnable implementiert noch `dry_run = 'transactional'` deklariert.
 */
class DryRunUnsupported extends RuntimeException
{
}
