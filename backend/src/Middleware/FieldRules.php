<?php

declare(strict_types=1);

namespace MedEx\Middleware;

use MedEx\Exceptions\HttpException;
use MedEx\Http\Request;
use MedEx\Http\Response;
use MedEx\Rules\InputRules;

/**
 * Shared text-field rules for every write request (same rules as the forms):
 * landmark (max 100, must look real), street (max 150), pharmacy name, email (max 254).
 * Values are also tidied (trimmed, no double spaces) before controllers read them.
 */
final class FieldRules implements Middleware
{
    public function handle(Request $request, callable $next): Response
    {
        if ($request->method() === 'GET' || $request->body() === []) {
            return $next($request);
        }
        foreach (['landmark' => fn ($v) => InputRules::checkLandmark($v),
                  'street' => fn ($v) => InputRules::checkStreet($v, false),
                  'shop_name' => fn ($v) => InputRules::checkShopName($v)] as $field => $check) {
            $value = $request->input($field);
            if (is_string($value) && trim($value) !== '') {
                $tidy = InputRules::tidySpaces($value);
                $request->setInput($field, $tidy);
                $problem = $check($tidy);
                if ($problem !== null) {
                    throw HttpException::badRequest($problem);
                }
            }
        }
        $email = $request->input('email');
        if (is_string($email) && mb_strlen($email) > InputRules::LIMIT_EMAIL) {
            throw HttpException::badRequest('Email must be at most ' . InputRules::LIMIT_EMAIL . ' characters.');
        }
        return $next($request);
    }
}
