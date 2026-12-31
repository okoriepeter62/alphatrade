<?php

/**
 * INVESTPRO OCR FUNCTION
 * Extracts text from identity document images using Tesseract.
 */

function extractDocumentText($imagePath)
{
    // Tesseract installation path
    $tesseractPath = "C:\\Program Files\\Tesseract-OCR\\tesseract.exe";

    // Check Tesseract installation
    if (!file_exists($tesseractPath)) {
        return false;
    }

    // Check uploaded image
    if (!file_exists($imagePath)) {
        return false;
    }

    // Build Tesseract command
    $command = escapeshellarg($tesseractPath)
        . " "
        . escapeshellarg($imagePath)
        . " stdout --psm 6 2>&1";

    // Execute OCR
    $output = shell_exec($command);

    // Check OCR result
    if ($output === null || trim($output) === '') {
        return false;
    }

    return trim($output);
}