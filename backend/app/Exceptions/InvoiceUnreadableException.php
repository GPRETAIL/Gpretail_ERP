<?php

namespace App\Exceptions;

use RuntimeException;

/** No reading service could read a bill. The message says why and is shown to the user. */
class InvoiceUnreadableException extends RuntimeException {}
