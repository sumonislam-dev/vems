<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A trip action the business rules refuse (wrong status, no vehicle, vehicle
 * busy, ...). The message is written for the user. Each caller decides how
 * to show it: the web as a flash error, the API as a 422 response.
 */
class TripActionException extends RuntimeException {}
