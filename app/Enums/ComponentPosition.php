<?php

namespace App\Enums;

enum ComponentPosition: string
{
    case Before = 'before';
    case After = 'after';
    case Prepend = 'prepend';
    case Append = 'append';
}
