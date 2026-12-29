<?php

namespace App\Services\AI\Tools;

/** The provider could not be reached or did not answer in time. Asking again does no harm. */
class ToolRequestTimedOut extends \RuntimeException {}
