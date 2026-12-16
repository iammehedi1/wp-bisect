<?php
/**
 * The request never got an HTTP response (DNS, connect, TLS, timeout). Retried,
 * never counted as "the problem reproduced".
 *
 * @package WPBisect
 */

namespace WPBisect;

final class TransportError extends \RuntimeException {
}
