<?php

use App\Support\AccessLogText;

it('turns stored log details into plain sentences', function () {
    expect(AccessLogText::details(['active' => false]))->toBe(['Switched off'])
        ->and(AccessLogText::details(['change' => 'moved', 'from' => '2026-12-19 09:30:00', 'to' => '2026-12-19 10:00:00']))
        ->toBe(['Moved from Sat 19 Dec, 9:30 AM to Sat 19 Dec, 10:00 AM'])
        ->and(AccessLogText::details(['document' => 'visit_record', 'notes' => false]))
        ->toBe(['Clinical notes left out', 'Document: Visit record'])
        ->and(AccessLogText::details(['pet_id' => '01ma3kwnf1kp6jhf7r0mkcskg8']))->toBe([])
        ->and(AccessLogText::details(null))->toBe([]);
});

it('names records and this computer in staff words', function () {
    expect(AccessLogText::record('ServiceType'))->toBe('Service')
        ->and(AccessLogText::record('App\\Models\\User'))->toBe('Staff account')
        ->and(AccessLogText::record('Owner'))->toBe('Owner')
        ->and(AccessLogText::ip('::1'))->toBe('This computer')
        ->and(AccessLogText::ip('192.168.1.20'))->toBe('192.168.1.20');
});
