<?php
/**
 * PHPUnit bootstrap for the pure unit suite.
 *
 * Loads only the Composer autoloader. WordPress and WooCommerce are deliberately
 * not loaded: the domain core must be testable without them (ARCHITECTURE.md §3.1).
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

require dirname( __DIR__ ) . '/vendor/autoload.php';
require_once dirname( __DIR__ ) . '/vendor-prefixed/autoload.php';
