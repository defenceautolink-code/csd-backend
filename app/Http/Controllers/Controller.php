<?php

namespace App\Http\Controllers;

abstract class Controller
{
    /**
     * Extract the first human-readable validation error message for API consumers
     */
    protected function firstValidationMessage(\Illuminate\Validation\ValidationException $e, string $fallback = 'Validation failed.'): string
    {
        $first = collect($e->errors())->flatten()->first();
        return is_string($first) && trim($first) !== '' ? $first : $fallback;
    }
}
