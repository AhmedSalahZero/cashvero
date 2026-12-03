<?php

namespace App\Services\DemoCompany;

/** A demo form was refused or threw: the whole demo build is rolled back. */
class DemoStepFailed extends \RuntimeException {}
