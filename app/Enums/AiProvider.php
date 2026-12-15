<?php

namespace App\Enums;

enum AiProvider: string
{
    use HasOptions;

    case Gemini = 'gemini';
    case Claude = 'claude';
}
