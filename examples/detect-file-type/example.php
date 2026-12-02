<?php

declare(strict_types=1);

// Tells what a received file is before you process it, for example an attachment from an
// inbound mailbox: a ZUGFeRD or Factur-X PDF, a CII or UBL e-invoice (XRechnung included),
// or a regular PDF or other file. Any file type can be sent. When the file is an e-invoice,
// the example validates it with the method the answer points to.

use InvoiceXml\ZugferdXrechnung\ApiException;
use InvoiceXml\ZugferdXrechnung\Client;
use InvoiceXml\ZugferdXrechnung\File;

require __DIR__ . '/../../vendor/autoload.php';

// Replace these values with your own.
const API_KEY = 'YOUR_API_KEY';
const FILE_PATH = 'invoices/attachment.pdf';

// Read the file first, so a wrong path stops the example before any API call.
if (!is_file(FILE_PATH) || !is_readable(FILE_PATH)) {
    echo 'Could not read ' . FILE_PATH . ".\n";
    echo "Set FILE_PATH at the top of example.php to a file on your machine.\n";
    exit(1);
}
$file = File::fromPath(FILE_PATH);

$client = new Client(API_KEY);

try {
    // 1. Ask what the file is.
    $meta = $client->extractMeta($file);
    echo "Type:            {$meta['type']}\n";
    echo 'E-invoice:       ' . ($meta['isEInvoice'] ? 'yes' : 'no') . "\n";
    echo 'Syntax:          ' . ($meta['syntax'] ?? '-') . "\n";
    echo 'Profile:         ' . ($meta['profile'] ?? '-') . "\n";
    echo 'Validate with:   ' . ($meta['validateWith'] ?? '-') . "\n";
    echo 'Has attachments: ' . ($meta['hasAttachments'] ? 'yes' : 'no') . "\n";

    if (!$meta['isEInvoice']) {
        echo "Not an e-invoice, nothing to validate.\n";
        exit(0);
    }

    // 2. Validate it with the method that matches the route the answer names.
    $result = match ($meta['validateWith']) {
        '/v1/validate/zugferd' => $client->validateZugferd($file),
        '/v1/validate/xrechnung' => $client->validateXrechnung($file),
        default => null,
    };

    if ($result === null) {
        echo "Validate this file with {$meta['validateWith']}, which this library does not cover.\n";
        exit(0);
    }

    echo ($result->valid ? 'Valid' : 'Not valid') . ". {$result->detail}\n";
    foreach ($result->errors as $error) {
        echo "  error   [{$error->rule}] {$error->message}\n";
    }
} catch (ApiException $e) {
    // For example an invalid API key, or a PDF that cannot be opened.
    echo "The API refused the request: {$e->getMessage()}\n";
    exit(1);
}
