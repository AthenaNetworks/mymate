<?php

namespace App\Actions\Discovery;

use RuntimeException;

/** The map a discovered device was being added to was deleted while it was being added. */
class TargetMapGone extends RuntimeException {}
