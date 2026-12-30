<?php

namespace App\Exceptions;

use RuntimeException;

/** One device's change can't be saved or undone. The message is for the operator; the others go on. */
class TopologyChangeRefused extends RuntimeException {}
