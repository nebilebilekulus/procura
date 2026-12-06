<?php
declare(strict_types=1);

/**
 * Temporary browser entry point for hosts without SSH/CLI access.
 * Copy this file to public/deployment-preflight.php only during a controlled
 * staging or release check, then delete the public copy immediately afterward.
 */
require dirname(__DIR__) . '/scripts/deployment-preflight.php';
