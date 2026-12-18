<?php

/* Friendly error pages (no personal data is ever shown here). */
return [
    'home' => 'Back to Today',
    '403' => ['title' => 'Not allowed', 'text' => 'Your account is not allowed to open this page. If you think it should be, ask the clinic admin.'],
    '404' => ['title' => 'Page not found', 'text' => 'We could not find that page. It may have been moved, or the link is wrong.'],
    '419' => ['title' => 'Page expired', 'text' => 'This page was open too long. Go back, reload it and try again.'],
    '429' => ['title' => 'Too many tries', 'text' => 'Please wait a minute and try again.'],
    '500' => ['title' => 'Something went wrong', 'text' => 'Sorry, something went wrong on our side. Nothing you entered has been lost if it was saved before this page. Please try again; if it keeps happening, tell the clinic admin.'],
    '503' => ['title' => 'Back soon', 'text' => 'The system is being updated or restored. Please try again in a few minutes.'],
];
