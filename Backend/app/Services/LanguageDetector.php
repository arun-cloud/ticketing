<?php

namespace App\Services;

class LanguageDetector
{
    public function detect(string $text): string
    {
        return preg_match('/[\x{0600}-\x{06FF}]/u', $text) ? 'ar' : 'en';
    }
}
