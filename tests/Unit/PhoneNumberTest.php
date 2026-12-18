<?php

use App\Support\PhoneNumber;

it('normalizes Philippine mobile numbers to E.164', function (string $input, ?string $expected) {
    expect(PhoneNumber::normalize($input))->toBe($expected);
})->with([
    ['0917 123 4567', '+639171234567'],
    ['09171234567', '+639171234567'],
    ['+63 917 123 4567', '+639171234567'],
    ['639171234567', '+639171234567'],
    ['9171234567', '+639171234567'],
    ['(02) 8123 4567', null],
    ['12345', null],
    ['', null],
]);

it('formats stored numbers for display', function () {
    expect(PhoneNumber::display('+639171234567'))->toBe('+63 917 123 4567')
        ->and(PhoneNumber::display(null))->toBe('');
});

it('turns search terms into digits that match stored numbers', function () {
    expect(PhoneNumber::searchDigits('0917 123'))->toBe('917123')
        ->and(PhoneNumber::searchDigits('+63917'))->toBe('917')
        ->and(PhoneNumber::searchDigits('Bantay'))->toBeNull()
        ->and(PhoneNumber::searchDigits('12'))->toBeNull();
});
