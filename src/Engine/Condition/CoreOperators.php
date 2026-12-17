<?php
/**
 * Core condition operators.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Engine\Condition;

use WPVibes\WebhookCraft\Domain\Contracts\ConditionOperatorInterface;
use WPVibes\WebhookCraft\Engine\Condition\Operators\ContainsOperator;
use WPVibes\WebhookCraft\Engine\Condition\Operators\EndsWithOperator;
use WPVibes\WebhookCraft\Engine\Condition\Operators\EqualsOperator;
use WPVibes\WebhookCraft\Engine\Condition\Operators\ExistsOperator;
use WPVibes\WebhookCraft\Engine\Condition\Operators\GreaterThanOperator;
use WPVibes\WebhookCraft\Engine\Condition\Operators\GreaterThanOrEqualOperator;
use WPVibes\WebhookCraft\Engine\Condition\Operators\InOperator;
use WPVibes\WebhookCraft\Engine\Condition\Operators\IsEmptyOperator;
use WPVibes\WebhookCraft\Engine\Condition\Operators\IsFalseOperator;
use WPVibes\WebhookCraft\Engine\Condition\Operators\IsNullOperator;
use WPVibes\WebhookCraft\Engine\Condition\Operators\IsTrueOperator;
use WPVibes\WebhookCraft\Engine\Condition\Operators\LessThanOperator;
use WPVibes\WebhookCraft\Engine\Condition\Operators\LessThanOrEqualOperator;
use WPVibes\WebhookCraft\Engine\Condition\Operators\NotEqualsOperator;
use WPVibes\WebhookCraft\Engine\Condition\Operators\NotInOperator;
use WPVibes\WebhookCraft\Engine\Condition\Operators\StartsWithOperator;

/**
 * The §9 condition operators. Registering them with WordPress is a later phase; this list is
 * the source for that registration and for tests.
 */
final class CoreOperators {

	/**
	 * New instances of every core operator.
	 *
	 * @return list<ConditionOperatorInterface>
	 */
	public static function all(): array {
		return array(
			new EqualsOperator(),
			new NotEqualsOperator(),
			new GreaterThanOperator(),
			new GreaterThanOrEqualOperator(),
			new LessThanOperator(),
			new LessThanOrEqualOperator(),
			new ContainsOperator(),
			new StartsWithOperator(),
			new EndsWithOperator(),
			new InOperator(),
			new NotInOperator(),
			new ExistsOperator(),
			new IsNullOperator(),
			new IsEmptyOperator(),
			new IsTrueOperator(),
			new IsFalseOperator(),
		);
	}
}
