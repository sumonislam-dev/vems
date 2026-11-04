<?php

namespace App\Services\VehicleTracking;

use RuntimeException;

/**
 * The vendor could not be reached or returned something unreadable. The
 * message never contains the request URL, because it holds the vendor
 * account name.
 */
class TrackerUnavailableException extends RuntimeException {}
