<?php

namespace App\Services\Ops;

use RuntimeException;

/** Could not reach the service, or the answer was lost: the request may or may not have been processed. */
class IntegrationTransportError extends RuntimeException {}
