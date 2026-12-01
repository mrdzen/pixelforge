<?php

namespace App\Services\Pixelforge\Exceptions;

/**
 * The call got no HTTP answer: connection error or timeout. For a create call the
 * outcome is unknown — Pixelforge may have created the generation.
 */
class PixelforgeUnreachable extends PixelforgeException {}
