<?php

namespace App\Services\Topics;

use RuntimeException;

/**
 * Wikipedia could not be asked (no answer, or too many requests): it is not that the topic does not exist.
 */
class WikipediaUnavailable extends RuntimeException {}
