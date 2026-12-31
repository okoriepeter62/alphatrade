<?php

function extractKYCDetails($text)
{
    $details = [
        'fullname' => null,
        'dob' => null,
        'nationality' => null,
        'id_number' => null
    ];

    // Extract full name
    if (preg_match('/FULL NAME:\s*(.+)/i', $text, $match)) {
        $details['fullname'] = trim($match[1]);
    }

    // Extract date of birth
    if (preg_match('/DATE OF BIRTH:\s*(\d{2}\/\d{2}\/\d{4})/i', $text, $match)) {
        $details['dob'] = trim($match[1]);
    }

    // Extract nationality
    if (preg_match('/NATIONALITY:\s*(.+)/i', $text, $match)) {
        $details['nationality'] = trim($match[1]);
    }

    // Extract ID number
    if (preg_match('/ID NUMBER:\s*([A-Z0-9\-]+)/i', $text, $match)) {
        $details['id_number'] = trim($match[1]);
    }

    return $details;
}