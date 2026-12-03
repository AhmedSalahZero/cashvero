<?php

namespace App\Services\DemoCompany;

/** The demo company belongs to one existing user; without that user nothing is built. */
class DemoOwnerMissing extends \RuntimeException {}
