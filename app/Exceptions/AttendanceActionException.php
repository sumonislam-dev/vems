<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * The attendance rules refused an action (for example, a break before the
 * day is open). The message is safe to show to the user.
 */
class AttendanceActionException extends RuntimeException {}
