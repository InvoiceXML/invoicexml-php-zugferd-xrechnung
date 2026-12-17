<?php

declare(strict_types=1);

namespace InvoiceXml\ZugferdXrechnung\Tests;

use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use InvoiceXml\ZugferdXrechnung\ApiException;
use InvoiceXml\ZugferdXrechnung\Client;
use InvoiceXml\ZugferdXrechnung\File;
use InvoiceXml\ZugferdXrechnung\TooManyRequestsException;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

final class ClientTest extends TestCase
{
    private MockHandler $mock;

    /** @var list<array{request: RequestInterface}> */
    private array $history = [];

    /** @var list<int> */
    private array $sleeps = [];

    private function client(Response ...$responses): Client
    {
        $this->mock = new MockHandler($responses);
        $this->history = [];
        $this->sleeps = [];
        $stack = HandlerStack::create($this->mock);
        $stack->push(Middleware::history($this->history));

        return new Client(
            'test-key',
            new GuzzleClient(['handler' => $stack]),
            sleep: function (int $seconds): void {
                $this->sleeps[] = $seconds;
            },
        );
    }

    private function lastRequest(): RequestInterface
    {
        return $this->history[array_key_last($this->history)]['request'];
    }

    /** @return array<string, mixed> */
    private static function invoice(): array
    {
        return [
            'invoiceNumber' => 'INV-2026-00045',
            'issueDate' => '2026-05-17',
            'currency' => 'EUR',
            'seller' => ['name' => 'Acme Engineering GmbH', 'vatIdentifier' => 'DE123456789'],
            'buyer' => ['name' => 'Globex SAS'],
            'lines' => [['quantity' => 10, 'priceDetails' => ['netPrice' => 150], 'vatInformation' => ['rate' => 19], 'item' => ['name' => 'Senior consulting']]],
        ];
    }

    private static function pdfResponse(string $name = 'invoice-zugferd-INV-1.pdf'): Response
    {
        return new Response(200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => "attachment; filename=\"{$name}\"; filename*=UTF-8''" . rawurlencode($name),
        ], '%PDF-1.7 test');
    }

    /** @param array<string, mixed> $body */
    private static function jsonResponse(array $body, int $status = 200, array $headers = []): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'] + $headers, json_encode($body, JSON_THROW_ON_ERROR));
    }

    /** @return array<string, mixed> */
    private static function email(): array
    {
        return [
            'from' => 'billing@acme.example',
            'to' => 'accounts@globex.example',
            'fromName' => 'Acme Billing',
            'cc' => ['anna@globex.example', 'ben@globex.example'],
            'bcc' => ['archive@acme.example'],
            'replyTo' => 'support@acme.example',
            'subject' => 'Your invoice',
            'message' => "Hello Anna,\n\nyour invoice is attached.",
        ];
    }

    private static function acceptedResponse(): Response
    {
        return self::jsonResponse(['status' => 'accepted', 'messageId' => 'msg-123']);
    }

    /**
     * Runs $call and returns the E_USER_DEPRECATED messages it raised, @-silenced ones included.
     *
     * @return list<string>
     */
    private static function deprecations(callable $call): array
    {
        $messages = [];
        set_error_handler(static function (int $level, string $message) use (&$messages): bool {
            $messages[] = $message;

            return true;
        }, E_USER_DEPRECATED);

        try {
            $call();
        } finally {
            restore_error_handler();
        }

        return $messages;
    }

    /** @return array<string, mixed> The paymentDetails of the last request's invoice. */
    private function sentPaymentDetails(): array
    {
        return json_decode((string) $this->lastRequest()->getBody(), true)['invoice']['paymentDetails'];
    }

    public function testCreateZugferdPostsEnvelopeAndReturnsPdf(): void
    {
        $client = $this->client(self::pdfResponse());

        $file = $client->createZugferd(self::invoice(), ['language' => 'de']);

        $request = $this->lastRequest();
        self::assertSame('POST', $request->getMethod());
        self::assertSame('https://api.invoicexml.com/v1/create/zugferd', (string) $request->getUri());
        self::assertSame('Bearer test-key', $request->getHeaderLine('Authorization'));
        self::assertSame('application/json', $request->getHeaderLine('Content-Type'));
        self::assertSame(
            ['invoice' => self::invoice(), 'options' => ['language' => 'de']],
            json_decode((string) $request->getBody(), true),
        );

        self::assertSame('%PDF-1.7 test', $file->contents);
        self::assertSame('invoice-zugferd-INV-1.pdf', $file->filename);
        self::assertSame('application/pdf', $file->contentType);
    }

    public function testCreateOmitsOptionsWhenEmpty(): void
    {
        $client = $this->client(new Response(200, ['Content-Type' => 'application/xml'], '<Invoice/>'));

        $file = $client->createXrechnung(self::invoice());

        self::assertSame('https://api.invoicexml.com/v1/create/xrechnung', (string) $this->lastRequest()->getUri());
        self::assertSame(['invoice' => self::invoice()], json_decode((string) $this->lastRequest()->getBody(), true));
        self::assertSame('invoice-xrechnung.xml', $file->filename);
        self::assertSame('application/xml', $file->contentType);
    }

    public function testPaymentAccountsAreSentAsGivenWithoutDeprecation(): void
    {
        $accounts = [
            ['paymentAccountIdentifier' => 'DE89370400440532013000', 'paymentAccountName' => 'Acme Engineering GmbH', 'bic' => 'COBADEFFXXX'],
            ['paymentAccountIdentifier' => 'DE75512108001245126199'],
        ];
        $client = $this->client(self::pdfResponse());

        $deprecations = self::deprecations(fn () => $client->createZugferd(self::invoice() + ['paymentDetails' => ['paymentAccounts' => $accounts]]));

        self::assertSame(['paymentAccounts' => $accounts], $this->sentPaymentDetails());
        self::assertSame([], $deprecations);
    }

    public function testDeprecatedAccountKeysAreSentAsTheFirstPaymentAccount(): void
    {
        $client = $this->client(self::pdfResponse());
        $invoice = self::invoice() + ['paymentDetails' => [
            'paymentMeansCode' => 58,
            'paymentAccountIdentifier' => 'DE89370400440532013000',
            'paymentAccountName' => 'Acme Engineering GmbH',
            'bic' => 'COBADEFFXXX',
        ]];

        $deprecations = self::deprecations(fn () => $client->createZugferd($invoice));

        self::assertSame([
            'paymentMeansCode' => 58,
            'paymentAccounts' => [['paymentAccountIdentifier' => 'DE89370400440532013000', 'paymentAccountName' => 'Acme Engineering GmbH', 'bic' => 'COBADEFFXXX']],
        ], $this->sentPaymentDetails());
        self::assertCount(1, $deprecations);
        self::assertStringContainsString('use paymentAccounts[0]', $deprecations[0]);
    }

    public function testDeprecatedAccountKeysOverwriteTheFirstOfTheGivenPaymentAccounts(): void
    {
        $client = $this->client(self::acceptedResponse());
        $invoice = self::invoice() + ['paymentDetails' => [
            'paymentAccounts' => [
                ['paymentAccountIdentifier' => 'DE02120300000000202051', 'paymentAccountName' => 'Hauptkonto'],
                ['paymentAccountIdentifier' => 'DE75512108001245126199'],
            ],
            'bic' => 'COBADEFFXXX',
            'paymentAccountIdentifier' => 'DE89370400440532013000',
        ]];

        $deprecations = self::deprecations(fn () => $client->emailXrechnung($invoice, self::email()));

        self::assertSame(['paymentAccounts' => [
            ['paymentAccountIdentifier' => 'DE89370400440532013000', 'paymentAccountName' => 'Hauptkonto', 'bic' => 'COBADEFFXXX'],
            ['paymentAccountIdentifier' => 'DE75512108001245126199'],
        ]], $this->sentPaymentDetails());
        self::assertCount(1, $deprecations);
    }

    public function testNullDeprecatedAccountKeyCreatesNoPaymentAccount(): void
    {
        $client = $this->client(new Response(200, ['Content-Type' => 'application/xml'], '<Invoice/>'));

        $deprecations = self::deprecations(fn () => $client->createCii(self::invoice() + ['paymentDetails' => ['paymentMeansCode' => 30, 'bic' => null]]));

        self::assertSame(['paymentMeansCode' => 30], $this->sentPaymentDetails());
        self::assertCount(1, $deprecations);
    }

    public function testPaymentDetailsWithOnlyANullDeprecatedAccountKeyAreNotSent(): void
    {
        $client = $this->client(self::pdfResponse());

        self::deprecations(fn () => $client->createZugferd(self::invoice() + ['paymentDetails' => ['paymentAccountIdentifier' => null]]));

        self::assertSame(['invoice' => self::invoice()], json_decode((string) $this->lastRequest()->getBody(), true));
    }

    public function testCreateXrechnungPassesSyntaxOption(): void
    {
        $client = $this->client(new Response(200, ['Content-Type' => 'application/xml'], '<rsm:CrossIndustryInvoice/>'));

        $client->createXrechnung(self::invoice(), ['syntax' => 'cii']);

        self::assertSame(['syntax' => 'cii'], json_decode((string) $this->lastRequest()->getBody(), true)['options']);
    }

    public function testCreateCiiPostsEnvelopeAndReturnsXml(): void
    {
        $client = $this->client(new Response(200, [
            'Content-Type' => 'application/xml; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="invoice-cii-INV-2026-00045.xml"',
        ], '<rsm:CrossIndustryInvoice/>'));

        $file = $client->createCii(self::invoice(), ['language' => 'de']);

        $request = $this->lastRequest();
        self::assertSame('POST', $request->getMethod());
        self::assertSame('https://api.invoicexml.com/v1/create/cii', (string) $request->getUri());
        self::assertSame('application/json', $request->getHeaderLine('Content-Type'));
        self::assertSame(
            ['invoice' => self::invoice(), 'options' => ['language' => 'de']],
            json_decode((string) $request->getBody(), true),
        );

        self::assertSame('<rsm:CrossIndustryInvoice/>', $file->contents);
        self::assertSame('invoice-cii-INV-2026-00045.xml', $file->filename);
        self::assertSame('application/xml', $file->contentType);
    }

    public function testCreateCiiOmitsOptionsWhenEmpty(): void
    {
        $client = $this->client(new Response(200, ['Content-Type' => 'application/xml'], '<rsm:CrossIndustryInvoice/>'));

        $file = $client->createCii(self::invoice());

        self::assertSame(['invoice' => self::invoice()], json_decode((string) $this->lastRequest()->getBody(), true));
        self::assertSame('invoice-cii.xml', $file->filename);
    }

    public function testCreatedCiiGoesStraightIntoEmbedZugferd(): void
    {
        $client = $this->client(
            new Response(200, ['Content-Type' => 'application/xml', 'Content-Disposition' => 'attachment; filename="invoice-cii-INV-1.xml"'], '<rsm:CrossIndustryInvoice/>'),
            self::pdfResponse(),
        );

        $xml = $client->createCii(self::invoice());
        $client->embedZugferd(new File('%PDF-1.7 visual', 'layout.pdf'), $xml);

        $body = (string) $this->lastRequest()->getBody();
        self::assertSame('https://api.invoicexml.com/v1/embed/zugferd', (string) $this->lastRequest()->getUri());
        self::assertStringContainsString("name=\"xml\"; filename=\"invoice-cii-INV-1.xml\"\r\nContent-Type: application/xml\r\n\r\n<rsm:CrossIndustryInvoice/>\r\n", $body);
    }

    public function testRejectedCreateCiiThrowsWithFindings(): void
    {
        $client = $this->client(self::jsonResponse([
            'title' => 'Invoice validation failed',
            'status' => 400,
            'errorCode' => 4001,
            'errors' => [['rule' => 'BR-CO-15', 'layer' => 'en16931', 'line' => null, 'message' => 'Total with VAT does not match.', 'fields' => ['totals.invoiceTotalWithVat'], 'raw' => null]],
        ], 400, ['Content-Type' => 'application/problem+json']));

        try {
            $client->createCii(self::invoice());
            self::fail('Expected ApiException');
        } catch (ApiException $e) {
            self::assertSame(400, $e->statusCode);
            self::assertSame(4001, $e->errorCode);
            self::assertSame('BR-CO-15', $e->errors[0]->rule);
            self::assertSame(['totals.invoiceTotalWithVat'], $e->errors[0]->fields);
        }
    }

    public function testCreateUblPostsEnvelopeAndReturnsXml(): void
    {
        $client = $this->client(new Response(200, [
            'Content-Type' => 'application/xml; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="invoice-ubl-INV-2026-00045.xml"',
        ], '<Invoice/>'));

        $file = $client->createUbl(self::invoice(), ['profile' => 'peppol-bis-3', 'language' => 'de']);

        $request = $this->lastRequest();
        self::assertSame('POST', $request->getMethod());
        self::assertSame('https://api.invoicexml.com/v1/create/ubl', (string) $request->getUri());
        self::assertSame('application/json', $request->getHeaderLine('Content-Type'));
        self::assertSame(
            ['invoice' => self::invoice(), 'options' => ['profile' => 'peppol-bis-3', 'language' => 'de']],
            json_decode((string) $request->getBody(), true),
        );

        self::assertSame('<Invoice/>', $file->contents);
        self::assertSame('invoice-ubl-INV-2026-00045.xml', $file->filename);
        self::assertSame('application/xml', $file->contentType);
    }

    public function testCreateUblOmitsOptionsWhenEmpty(): void
    {
        $client = $this->client(new Response(200, ['Content-Type' => 'application/xml'], '<Invoice/>'));

        $file = $client->createUbl(self::invoice());

        self::assertSame(['invoice' => self::invoice()], json_decode((string) $this->lastRequest()->getBody(), true));
        self::assertSame('invoice-ubl.xml', $file->filename);
    }

    public function testRejectedCreateUblThrowsWithFindings(): void
    {
        $client = $this->client(self::jsonResponse([
            'title' => 'Invoice validation failed',
            'status' => 400,
            'errorCode' => 4001,
            'errors' => [['rule' => 'PEPPOL-EN16931-R010', 'layer' => 'cius', 'line' => null, 'message' => 'Buyer electronic address must be provided.', 'fields' => ['buyer.electronicAddress'], 'raw' => null]],
        ], 400, ['Content-Type' => 'application/problem+json']));

        try {
            $client->createUbl(self::invoice(), ['profile' => 'peppol-bis-3']);
            self::fail('Expected ApiException');
        } catch (ApiException $e) {
            self::assertSame(400, $e->statusCode);
            self::assertSame(4001, $e->errorCode);
            self::assertSame('PEPPOL-EN16931-R010', $e->errors[0]->rule);
            self::assertSame(['buyer.electronicAddress'], $e->errors[0]->fields);
        }
    }

    public function testRejectedCreateThrowsWithFindings(): void
    {
        $client = $this->client(self::jsonResponse([
            'type' => 'https://tools.ietf.org/html/rfc9110#section-15.5.1',
            'title' => 'Invoice validation failed',
            'status' => 400,
            'detail' => 'The generated invoice violates 1 rule.',
            'valid' => false,
            'errorCode' => 4001,
            'errors' => [[
                'rule' => 'BR-DE-15',
                'layer' => 'cius',
                'line' => 12,
                'message' => 'The buyer reference (Leitweg-ID) is missing.',
                'fields' => ['buyerReference'],
                'raw' => '[BR-DE-15] ...',
            ]],
            'warnings' => [],
        ], 400, ['Content-Type' => 'application/problem+json']));

        try {
            $client->createXrechnung(self::invoice());
            self::fail('Expected ApiException');
        } catch (ApiException $e) {
            self::assertSame(400, $e->statusCode);
            self::assertSame(4001, $e->errorCode);
            self::assertSame('Invoice validation failed', $e->title);
            self::assertCount(1, $e->errors);
            self::assertSame('BR-DE-15', $e->errors[0]->rule);
            self::assertSame('cius', $e->errors[0]->layer);
            self::assertSame(12, $e->errors[0]->line);
            self::assertSame('BR-DE-15', $e->errors[0]->data['rule']);
            self::assertSame(['buyerReference'], $e->errors[0]->fields);
            self::assertStringContainsString('400', $e->getMessage());
        }
    }

    public function testModelErrorFindingsWithoutRuleAreMapped(): void
    {
        $client = $this->client(self::jsonResponse([
            'title' => 'One or more validation errors occurred.',
            'status' => 400,
            'errorCode' => 4002,
            'errors' => [['rule' => null, 'layer' => null, 'line' => null, 'message' => 'The seller name is required.', 'fields' => ['seller.name'], 'raw' => null]],
        ], 400));

        try {
            $client->createZugferd(self::invoice());
            self::fail('Expected ApiException');
        } catch (ApiException $e) {
            self::assertSame(4002, $e->errorCode);
            self::assertNull($e->errors[0]->rule);
            self::assertNull($e->errors[0]->layer);
            self::assertSame(['seller.name'], $e->errors[0]->fields);
        }
    }

    public function testValidateZugferdUploadsMultipartAndMapsResult(): void
    {
        $client = $this->client(self::jsonResponse([
            'valid' => false,
            'detail' => 'The invoice violates 1 rule.',
            'data' => ['hasEmbeddedXml' => true, 'schemaValid' => true, 'schematronValid' => false, 'profile' => 'en16931'],
            'errors' => [['rule' => 'BR-CO-15', 'layer' => 'en16931', 'line' => 88, 'message' => 'Total with VAT does not match.', 'fields' => ['totals.amountDueForPayment'], 'raw' => 'x']],
            'warnings' => [],
            'report' => [['name' => 'Invoice number', 'path' => 'invoiceNumber', 'value' => 'INV-1', 'isValid' => true, 'errors' => [], 'warnings' => []]],
        ]));

        $result = $client->validateZugferd(new File('%PDF-1.7 bytes', 'invoice.pdf'));

        $request = $this->lastRequest();
        self::assertSame('https://api.invoicexml.com/v1/validate/zugferd', (string) $request->getUri());
        self::assertStringStartsWith('multipart/form-data; boundary=', $request->getHeaderLine('Content-Type'));
        $body = (string) $request->getBody();
        self::assertStringContainsString('Content-Disposition: form-data; name="file"; filename="invoice.pdf"', $body);
        self::assertStringContainsString('Content-Type: application/pdf', $body);
        self::assertStringContainsString('%PDF-1.7 bytes', $body);

        self::assertFalse($result->valid);
        self::assertSame('The invoice violates 1 rule.', $result->detail);
        self::assertSame('en16931', $result->data['profile']);
        self::assertSame('BR-CO-15', $result->errors[0]->rule);
        self::assertSame('en16931', $result->errors[0]->layer);
        self::assertSame('invoiceNumber', $result->report[0]['path']);
    }

    public function testValidateZugferdMapsPdfAFailure(): void
    {
        $client = $this->client(self::jsonResponse([
            'valid' => false,
            'detail' => 'The embedded XML is valid, but the PDF is not a valid PDF/A-3 document.',
            'data' => ['hasEmbeddedXml' => true, 'pdfaValid' => false, 'schemaValid' => true, 'schematronValid' => true, 'profile' => 'en16931'],
            'errors' => [[
                'rule' => 'PDFA-6.3.2-2',
                'layer' => 'pdfa',
                'line' => null,
                'message' => 'If present, the F key\'s Print flag bit shall be set to 1.',
                'fields' => [],
                'raw' => '[PDFA-6.3.2-2] PDFA: ISO 19005-3:2012, clause 6.3.2, test 2, 1 failed check',
            ]],
            'warnings' => [],
        ]));

        $result = $client->validateZugferd(new File('%PDF-1.7 bytes', 'invoice.pdf'));

        self::assertFalse($result->valid);
        self::assertFalse($result->data['pdfaValid']);
        self::assertTrue($result->data['schemaValid']);
        self::assertCount(1, $result->errors);
        self::assertSame('PDFA-6.3.2-2', $result->errors[0]->rule);
        self::assertSame('pdfa', $result->errors[0]->layer);
        self::assertSame([], $result->errors[0]->fields);
    }

    public function testValidateXrechnungReadsFileFromPath(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'ixml') . '.xml';
        file_put_contents($path, '<?xml version="1.0"?><Invoice/>');

        try {
            $client = $this->client(self::jsonResponse(['valid' => true, 'errors' => [], 'warnings' => []]));
            $result = $client->validateXrechnung($path);
        } finally {
            unlink($path);
        }

        $body = (string) $this->lastRequest()->getBody();
        self::assertSame('https://api.invoicexml.com/v1/validate/xrechnung', (string) $this->lastRequest()->getUri());
        self::assertStringContainsString('filename="' . basename($path) . '"', $body);
        self::assertStringContainsString('Content-Type: application/xml', $body);
        self::assertTrue($result->valid);
        self::assertSame([], $result->errors);
        self::assertSame([], $result->report);
    }

    public function testEmbedZugferdSendsBothPartsAndSkipValidation(): void
    {
        $client = $this->client(self::pdfResponse());

        $client->embedZugferd(new File('%PDF-1.7 visual', 'visual.pdf'), new File('<rsm:CrossIndustryInvoice/>', 'factur-x.xml'), true);

        $body = (string) $this->lastRequest()->getBody();
        self::assertSame('https://api.invoicexml.com/v1/embed/zugferd', (string) $this->lastRequest()->getUri());
        self::assertStringContainsString('name="pdf"; filename="visual.pdf"', $body);
        self::assertStringContainsString('name="xml"; filename="factur-x.xml"', $body);
        self::assertStringContainsString("name=\"skipValidation\"\r\n\r\ntrue", $body);
    }

    public function testEmbedZugferdOmitsSkipValidationByDefault(): void
    {
        $client = $this->client(self::pdfResponse());

        $client->embedZugferd(new File('%PDF', 'a.pdf'), new File('<x/>', 'a.xml'));

        self::assertStringNotContainsString('skipValidation', (string) $this->lastRequest()->getBody());
    }

    public function testEmailZugferdPostsEnvelopeAndReturnsMessageId(): void
    {
        $client = $this->client(self::acceptedResponse());

        $result = $client->emailZugferd(self::invoice(), self::email(), ['language' => 'de']);

        $request = $this->lastRequest();
        self::assertSame('POST', $request->getMethod());
        self::assertSame('https://api.invoicexml.com/v1/create/zugferd/email', (string) $request->getUri());
        self::assertSame('application/json', $request->getHeaderLine('Content-Type'));
        self::assertSame(
            ['invoice' => self::invoice(), 'options' => ['language' => 'de'], 'email' => self::email()],
            json_decode((string) $request->getBody(), true),
        );

        self::assertSame('accepted', $result->status);
        self::assertSame('msg-123', $result->messageId);
        self::assertSame(['status' => 'accepted', 'messageId' => 'msg-123'], $result->body);
    }

    public function testEmailXrechnungPostsToItsRouteWithSyntaxOption(): void
    {
        $client = $this->client(self::acceptedResponse());

        $result = $client->emailXrechnung(self::invoice(), self::email(), ['syntax' => 'cii']);

        $body = json_decode((string) $this->lastRequest()->getBody(), true);
        self::assertSame('https://api.invoicexml.com/v1/create/xrechnung/email', (string) $this->lastRequest()->getUri());
        self::assertSame(['syntax' => 'cii'], $body['options']);
        self::assertSame(self::email(), $body['email']);
        self::assertSame('msg-123', $result->messageId);
    }

    public function testEmailOmitsOptionsAndUnsetEmailFields(): void
    {
        $client = $this->client(self::acceptedResponse());

        $client->emailZugferd(self::invoice(), [
            'from' => 'billing@acme.example',
            'to' => 'accounts@globex.example',
            'fromName' => null,
            'cc' => [],
            'subject' => '',
        ]);

        self::assertSame(
            ['invoice' => self::invoice(), 'email' => ['from' => 'billing@acme.example', 'to' => 'accounts@globex.example']],
            json_decode((string) $this->lastRequest()->getBody(), true),
        );
    }

    public function testEmailEmbeddedZugferdSendsPartsAndEmailFields(): void
    {
        $client = $this->client(self::acceptedResponse());

        $result = $client->emailEmbeddedZugferd(new File('%PDF-1.7 visual', 'visual.pdf'), new File('<rsm:CrossIndustryInvoice/>', 'factur-x.xml'), self::email());

        $request = $this->lastRequest();
        $body = (string) $request->getBody();
        self::assertSame('https://api.invoicexml.com/v1/embed/zugferd/email', (string) $request->getUri());
        self::assertStringStartsWith('multipart/form-data; boundary=', $request->getHeaderLine('Content-Type'));
        self::assertStringContainsString('name="pdf"; filename="visual.pdf"', $body);
        self::assertStringContainsString('name="xml"; filename="factur-x.xml"', $body);
        self::assertStringContainsString("name=\"email.from\"\r\n\r\nbilling@acme.example\r\n", $body);
        self::assertStringContainsString("name=\"email.fromName\"\r\n\r\nAcme Billing\r\n", $body);
        self::assertStringContainsString("name=\"email.to\"\r\n\r\naccounts@globex.example\r\n", $body);
        self::assertStringContainsString("name=\"email.replyTo\"\r\n\r\nsupport@acme.example\r\n", $body);
        self::assertStringContainsString("name=\"email.subject\"\r\n\r\nYour invoice\r\n", $body);
        self::assertStringContainsString("name=\"email.message\"\r\n\r\nHello Anna,\n\nyour invoice is attached.\r\n", $body);
        self::assertStringNotContainsString('skipValidation', $body);

        self::assertSame('accepted', $result->status);
        self::assertSame('msg-123', $result->messageId);
    }

    public function testEmailEmbeddedZugferdSendsOneFormPartPerCopyAddress(): void
    {
        $client = $this->client(self::acceptedResponse());

        $client->emailEmbeddedZugferd(new File('%PDF', 'a.pdf'), new File('<x/>', 'a.xml'), self::email());

        $body = (string) $this->lastRequest()->getBody();
        self::assertSame(2, substr_count($body, 'name="email.cc"'));
        self::assertSame(1, substr_count($body, 'name="email.bcc"'));
        self::assertStringContainsString("name=\"email.cc\"\r\n\r\nanna@globex.example\r\n", $body);
        self::assertStringContainsString("name=\"email.cc\"\r\n\r\nben@globex.example\r\n", $body);
        self::assertStringContainsString("name=\"email.bcc\"\r\n\r\narchive@acme.example\r\n", $body);
        self::assertStringNotContainsString('email.cc[', $body);
    }

    public function testEmailEmbeddedZugferdOmitsUnsetEmailFields(): void
    {
        $client = $this->client(self::acceptedResponse());

        $client->emailEmbeddedZugferd(new File('%PDF', 'a.pdf'), new File('<x/>', 'a.xml'), [
            'from' => 'billing@acme.example',
            'to' => 'accounts@globex.example',
            'fromName' => null,
            'cc' => [],
            'subject' => '',
        ]);

        $body = (string) $this->lastRequest()->getBody();
        self::assertSame(2, substr_count($body, 'name="email.'));
        self::assertStringContainsString('name="email.from"', $body);
        self::assertStringContainsString('name="email.to"', $body);
    }

    public function testEmailDomainNotVerifiedThrows(): void
    {
        $client = $this->client(self::jsonResponse([
            'title' => 'Sender domain not verified',
            'status' => 400,
            'detail' => 'The domain acme.example has not finished verification.',
            'errorCode' => 4022,
        ], 400, ['Content-Type' => 'application/problem+json']));

        try {
            $client->emailZugferd(self::invoice(), self::email());
            self::fail('Expected ApiException');
        } catch (ApiException $e) {
            self::assertSame(400, $e->statusCode);
            self::assertSame(4022, $e->errorCode);
            self::assertSame('Sender domain not verified', $e->title);
        }

        self::assertCount(1, $this->history);
    }

    public function testEmailRetriesAfter429WithTheSameBody(): void
    {
        $client = $this->client(
            self::jsonResponse(['status' => 429, 'errorCode' => 4019], 429, ['Retry-After' => '7']),
            self::acceptedResponse(),
        );

        $result = $client->emailEmbeddedZugferd(new File('%PDF', 'a.pdf'), new File('<x/>', 'a.xml'), self::email());

        self::assertSame([7], $this->sleeps);
        self::assertCount(2, $this->history);
        self::assertSame(
            (string) $this->history[0]['request']->getBody(),
            (string) $this->history[1]['request']->getBody(),
        );
        self::assertSame('msg-123', $result->messageId);
    }

    public function testEmailIsNotResentAfterServerError(): void
    {
        $client = $this->client(
            self::jsonResponse(['title' => 'Service Unavailable', 'status' => 503, 'errorCode' => 4023], 503),
            self::acceptedResponse(),
        );

        try {
            $client->emailZugferd(self::invoice(), self::email());
            self::fail('Expected ApiException');
        } catch (ApiException $e) {
            self::assertSame(503, $e->statusCode);
        }

        self::assertCount(1, $this->history);
        self::assertSame([], $this->sleeps);
    }

    public function testEmailRefusesAListInASingleValueFieldOnBothRouteTypes(): void
    {
        $client = $this->client();

        foreach (['from', 'fromName', 'to', 'replyTo', 'subject', 'message'] as $field) {
            $email = [$field => ['one@acme.example', 'two@acme.example']] + self::email();
            $sends = [
                static fn () => $client->emailZugferd(self::invoice(), $email),
                static fn () => $client->emailEmbeddedZugferd(new File('%PDF', 'a.pdf'), new File('<x/>', 'a.xml'), $email),
            ];

            foreach ($sends as $send) {
                try {
                    $send();
                    self::fail('Expected InvalidArgumentException');
                } catch (\InvalidArgumentException $e) {
                    self::assertStringContainsString("email.{$field}", $e->getMessage());
                }
            }
        }

        self::assertCount(0, $this->history);
    }

    public function testEmailDropsBlankCopyAddressesOnBothRouteTypes(): void
    {
        $email = [
            'from' => 'billing@acme.example',
            'to' => 'accounts@globex.example',
            'cc' => [' ', ' anna@globex.example '],
            'bcc' => [''],
        ];
        $client = $this->client(self::acceptedResponse(), self::acceptedResponse());

        $client->emailZugferd(self::invoice(), $email);
        $sent = json_decode((string) $this->lastRequest()->getBody(), true);
        self::assertSame(
            ['from' => 'billing@acme.example', 'to' => 'accounts@globex.example', 'cc' => ['anna@globex.example']],
            $sent['email'],
        );

        $client->emailEmbeddedZugferd(new File('%PDF', 'a.pdf'), new File('<x/>', 'a.xml'), $email);
        $body = (string) $this->lastRequest()->getBody();
        self::assertSame(1, substr_count($body, 'name="email.cc"'));
        self::assertStringContainsString("name=\"email.cc\"\r\n\r\nanna@globex.example\r\n", $body);
        self::assertStringNotContainsString('name="email.bcc"', $body);
    }

    public function testEmailTurnsASingleCopyAddressIntoAListOnBothRouteTypes(): void
    {
        $email = ['from' => 'billing@acme.example', 'to' => 'accounts@globex.example', 'cc' => 'anna@globex.example'];
        $client = $this->client(self::acceptedResponse(), self::acceptedResponse());

        $client->emailZugferd(self::invoice(), $email);
        $sent = json_decode((string) $this->lastRequest()->getBody(), true);
        self::assertSame(['anna@globex.example'], $sent['email']['cc']);

        $client->emailEmbeddedZugferd(new File('%PDF', 'a.pdf'), new File('<x/>', 'a.xml'), $email);
        $body = (string) $this->lastRequest()->getBody();
        self::assertSame(1, substr_count($body, 'name="email.cc"'));
        self::assertStringContainsString("name=\"email.cc\"\r\n\r\nanna@globex.example\r\n", $body);
    }

    public function testEmailRefusesTextThatIsNotValidUtf8OnBothRouteTypes(): void
    {
        $client = $this->client();
        $emails = [
            ['subject' => "Rechnung f\xFCr M\xE4rz"] + self::email(),
            ['cc' => ["m\xFCller@globex.example"]] + self::email(),
        ];

        foreach ($emails as $email) {
            $sends = [
                static fn () => $client->emailZugferd(self::invoice(), $email),
                static fn () => $client->emailEmbeddedZugferd(new File('%PDF', 'a.pdf'), new File('<x/>', 'a.xml'), $email),
            ];

            foreach ($sends as $send) {
                try {
                    $send();
                    self::fail('Expected InvalidArgumentException');
                } catch (\InvalidArgumentException $e) {
                    self::assertStringContainsString('UTF-8', $e->getMessage());
                }
            }
        }

        self::assertCount(0, $this->history);
    }

    public function testEmailEmbeddedZugferdSendsNonAsciiSubjectAndSenderNameAsUtf8(): void
    {
        $client = $this->client(self::acceptedResponse());

        $client->emailEmbeddedZugferd(new File('%PDF', 'a.pdf'), new File('<x/>', 'a.xml'), [
            'from' => 'billing@acme.example',
            'to' => 'accounts@globex.example',
            'fromName' => 'Müller & Söhne',
            'subject' => 'Rechnung für März',
        ]);

        $body = (string) $this->lastRequest()->getBody();
        self::assertStringContainsString("name=\"email.fromName\"\r\n\r\nMüller & Söhne\r\n", $body);
        self::assertStringContainsString("name=\"email.subject\"\r\n\r\nRechnung für März\r\n", $body);
    }

    public function testRenderXmlPostsToItsRouteWithEveryOption(): void
    {
        $client = $this->client(self::pdfResponse('invoice.pdf'));

        $file = $client->renderXmlToPdf(new File('<Invoice/>', 'x.xml'), 'de', 'https://example.com/logo.png', true);

        $body = (string) $this->lastRequest()->getBody();
        self::assertSame('https://api.invoicexml.com/v1/render/xml/to/pdf', (string) $this->lastRequest()->getUri());
        self::assertStringContainsString('name="file"; filename="x.xml"', $body);
        self::assertStringContainsString("name=\"language\"\r\n\r\nde\r\n", $body);
        self::assertStringContainsString("name=\"logoUrl\"\r\n\r\nhttps://example.com/logo.png\r\n", $body);
        self::assertStringContainsString("name=\"includeQrCode\"\r\n\r\ntrue\r\n", $body);
        self::assertSame('invoice.pdf', $file->filename);
        self::assertSame('application/pdf', $file->contentType);
    }

    public function testRenderXmlTakesEveryXmlFormatOnTheSameRoute(): void
    {
        $client = $this->client(self::pdfResponse('invoice.pdf'), self::pdfResponse('invoice.pdf'));

        $client->renderXmlToPdf(new File('<Invoice/>', 'xrechnung.xml'));
        self::assertSame('https://api.invoicexml.com/v1/render/xml/to/pdf', (string) $this->lastRequest()->getUri());

        $client->renderXmlToPdf(new File('<rsm:CrossIndustryInvoice/>', 'c.xml'));
        self::assertSame('https://api.invoicexml.com/v1/render/xml/to/pdf', (string) $this->lastRequest()->getUri());
        self::assertStringContainsString('name="file"; filename="c.xml"', (string) $this->lastRequest()->getBody());
    }

    public function testRenderXmlSendsQrCodeSwitchAsText(): void
    {
        $client = $this->client(self::pdfResponse('invoice.pdf'), self::pdfResponse('invoice.pdf'));

        $client->renderXmlToPdf(new File('<Invoice/>', 'x.xml'), includeQrCode: true);
        self::assertStringContainsString("name=\"includeQrCode\"\r\n\r\ntrue\r\n", (string) $this->lastRequest()->getBody());

        $client->renderXmlToPdf(new File('<Invoice/>', 'x.xml'), includeQrCode: false);
        self::assertStringContainsString("name=\"includeQrCode\"\r\n\r\nfalse\r\n", (string) $this->lastRequest()->getBody());
    }

    public function testRenderOmitsUnsetOptions(): void
    {
        $client = $this->client(self::pdfResponse('invoice.pdf'));

        $client->renderXmlToPdf(new File('<Invoice/>', 'x.xml'));

        $body = (string) $this->lastRequest()->getBody();
        self::assertSame(1, substr_count($body, 'form-data; name="'));
        self::assertStringContainsString('name="file"; filename="x.xml"', $body);
    }

    public function testConvertToXmlPostsTheFileAndReturnsTheXml(): void
    {
        $routes = [
            'convertZugferdToUbl' => 'zugferd/to/ubl',
            'convertZugferdToCii' => 'zugferd/to/cii',
            'convertXrechnungToUbl' => 'xrechnung/to/ubl',
            'convertXrechnungToCii' => 'xrechnung/to/cii',
            'convertUblToXrechnung' => 'ubl/to/xrechnung',
            'convertCiiToXrechnung' => 'cii/to/xrechnung',
        ];

        foreach ($routes as $method => $route) {
            $client = $this->client(new Response(200, ['Content-Type' => 'application/xml'], '<Invoice/>'));

            $file = $client->{$method}(new File('<in/>', 'in.xml'), validationLanguage: 'de');

            $body = (string) $this->lastRequest()->getBody();
            self::assertSame("https://api.invoicexml.com/v1/convert/{$route}", (string) $this->lastRequest()->getUri());
            self::assertStringContainsString('name="file"; filename="in.xml"', $body);
            self::assertStringContainsString("name=\"validationLanguage\"\r\n\r\nde\r\n", $body);
            self::assertStringNotContainsString('name="language"', $body);
            self::assertSame('<Invoice/>', $file->contents);
            self::assertSame('application/xml', $file->contentType);
        }
    }

    public function testConvertToZugferdSendsLanguageAndValidationLanguage(): void
    {
        $routes = [
            'convertCiiToZugferd' => 'cii/to/zugferd',
            'convertUblToZugferd' => 'ubl/to/zugferd',
            'convertXrechnungToZugferd' => 'xrechnung/to/zugferd',
        ];

        foreach ($routes as $method => $route) {
            $client = $this->client(self::pdfResponse());

            $file = $client->{$method}(new File('<in/>', 'in.xml'), 'de', 'fr');

            $body = (string) $this->lastRequest()->getBody();
            self::assertSame("https://api.invoicexml.com/v1/convert/{$route}", (string) $this->lastRequest()->getUri());
            self::assertStringContainsString("name=\"language\"\r\n\r\nde\r\n", $body);
            self::assertStringContainsString("name=\"validationLanguage\"\r\n\r\nfr\r\n", $body);
            self::assertSame('invoice-zugferd-INV-1.pdf', $file->filename);
        }
    }

    public function testConvertOmitsUnsetOptions(): void
    {
        $sends = [
            static fn (Client $client) => $client->convertZugferdToUbl(new File('%PDF', 'a.pdf')),
            static fn (Client $client) => $client->convertCiiToZugferd(new File('<x/>', 'a.xml')),
        ];

        foreach ($sends as $send) {
            $client = $this->client(self::pdfResponse());

            $send($client);

            self::assertSame(1, substr_count((string) $this->lastRequest()->getBody(), 'form-data; name="'));
        }
    }

    public function testConvertUsesAFallbackFilenameWithoutContentDisposition(): void
    {
        $client = $this->client(new Response(200, ['Content-Type' => 'application/xml'], '<Invoice/>'));

        self::assertSame('invoice-xrechnung.xml', $client->convertCiiToXrechnung(new File('<x/>', 'a.xml'))->filename);
    }

    public function testFailedConversionThrowsWithFindings(): void
    {
        $client = $this->client(self::jsonResponse([
            'title' => 'Invoice validation failed',
            'status' => 400,
            'errorCode' => 4002,
            'errors' => [['rule' => 'BR-DE-15', 'layer' => 'cius', 'line' => null, 'message' => 'Die Leitweg-ID fehlt.', 'fields' => ['buyerReference'], 'raw' => null]],
        ], 400, ['Content-Type' => 'application/problem+json']));

        try {
            $client->convertUblToXrechnung(new File('<Invoice/>', 'in.xml'), 'de');
            self::fail('Expected ApiException');
        } catch (ApiException $e) {
            self::assertSame(400, $e->statusCode);
            self::assertSame(4002, $e->errorCode);
            self::assertSame('BR-DE-15', $e->errors[0]->rule);
        }
    }

    public function testValidateZugferdReportReturnsPdfAndValidVerdict(): void
    {
        $client = $this->client(new Response(200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="in-report.pdf"',
            'X-Invoice-Valid' => 'true',
        ], '%PDF-1.7 report'));

        $report = $client->validateZugferdReport(new File('%PDF', 'in.pdf'), 'de');

        $body = (string) $this->lastRequest()->getBody();
        self::assertSame('https://api.invoicexml.com/v1/validate/zugferd/report', (string) $this->lastRequest()->getUri());
        self::assertStringContainsString('name="file"; filename="in.pdf"', $body);
        self::assertStringContainsString("name=\"validationLanguage\"\r\n\r\nde\r\n", $body);
        self::assertTrue($report->valid);
        self::assertSame('%PDF-1.7 report', $report->file->contents);
        self::assertSame('in-report.pdf', $report->file->filename);
        self::assertSame('application/pdf', $report->file->contentType);
    }

    public function testValidateXrechnungReportReturnsFailedVerdictAsResult(): void
    {
        $client = $this->client(new Response(200, ['Content-Type' => 'application/pdf', 'X-Invoice-Valid' => 'false'], '%PDF-1.7 report'));

        $report = $client->validateXrechnungReport(new File('<Invoice/>', 'x.xml'));

        $body = (string) $this->lastRequest()->getBody();
        self::assertSame('https://api.invoicexml.com/v1/validate/xrechnung/report', (string) $this->lastRequest()->getUri());
        self::assertStringNotContainsString('validationLanguage', $body);
        self::assertSame(1, substr_count($body, 'form-data; name="'));
        self::assertFalse($report->valid);
        self::assertSame('%PDF-1.7 report', $report->file->contents);
        self::assertSame('validation-report.pdf', $report->file->filename);
    }

    public function testValidateReportWithoutVerdictHeaderHasNullValid(): void
    {
        $client = $this->client(new Response(200, ['Content-Type' => 'application/pdf'], '%PDF-1.7 report'));

        $report = $client->validateZugferdReport(new File('%PDF', 'in.pdf'));

        self::assertNull($report->valid);
        self::assertSame('%PDF-1.7 report', $report->file->contents);
    }

    public function testValidateReportWithMalformedFileThrows(): void
    {
        $client = $this->client(self::jsonResponse([
            'title' => 'Invalid XML',
            'status' => 400,
            'detail' => 'The uploaded file is not well-formed XML.',
            'errorCode' => 4001,
        ], 400, ['Content-Type' => 'application/problem+json']));

        try {
            $client->validateXrechnungReport(new File('not xml', 'x.xml'));
            self::fail('Expected ApiException');
        } catch (ApiException $e) {
            self::assertSame(400, $e->statusCode);
            self::assertSame(4001, $e->errorCode);
            self::assertSame('Invalid XML', $e->title);
        }
    }

    public function testTransformToZugferdSendsEveryOption(): void
    {
        $client = $this->client(self::pdfResponse());

        $file = $client->transformToZugferd(new File('%PDF', 'scan.pdf'), 'auto', true, true, 'de');

        $body = (string) $this->lastRequest()->getBody();
        self::assertSame('https://api.invoicexml.com/v1/transform/to/zugferd', (string) $this->lastRequest()->getUri());
        self::assertStringContainsString('name="file"; filename="scan.pdf"', $body);
        self::assertStringContainsString("name=\"language\"\r\n\r\nauto\r\n", $body);
        self::assertStringContainsString("name=\"preserveOriginalPdf\"\r\n\r\ntrue\r\n", $body);
        self::assertStringContainsString("name=\"includeAdvancedProperties\"\r\n\r\ntrue\r\n", $body);
        self::assertStringContainsString("name=\"validationLanguage\"\r\n\r\nde\r\n", $body);
        self::assertSame('invoice-zugferd-INV-1.pdf', $file->filename);
    }

    public function testTransformToZugferdReallySendsIncludeAdvancedPropertiesFalse(): void
    {
        $client = $this->client(self::pdfResponse());

        $client->transformToZugferd(new File('%PDF', 'scan.pdf'), includeAdvancedProperties: false);

        $body = (string) $this->lastRequest()->getBody();
        self::assertStringContainsString("name=\"includeAdvancedProperties\"\r\n\r\nfalse\r\n", $body);
        self::assertSame(2, substr_count($body, 'form-data; name="'));
    }

    public function testTransformToZugferdOmitsUnsetOptions(): void
    {
        $client = $this->client(self::pdfResponse());

        $client->transformToZugferd(new File('%PDF', 'scan.pdf'));

        self::assertSame(1, substr_count((string) $this->lastRequest()->getBody(), 'form-data; name="'));
    }

    public function testTransformToXrechnungSendsBuyerReference(): void
    {
        $client = $this->client(new Response(200, ['Content-Type' => 'application/xml'], '<Invoice/>'));

        $file = $client->transformToXrechnung(new File('%PDF', 'scan.pdf'), '08111-00234-45', 'de');

        $body = (string) $this->lastRequest()->getBody();
        self::assertSame('https://api.invoicexml.com/v1/transform/to/xrechnung', (string) $this->lastRequest()->getUri());
        self::assertStringContainsString("name=\"buyerReference\"\r\n\r\n08111-00234-45\r\n", $body);
        self::assertStringContainsString("name=\"validationLanguage\"\r\n\r\nde\r\n", $body);
        self::assertStringNotContainsString('name="language"', $body);
        self::assertSame('invoice-xrechnung.xml', $file->filename);
    }

    public function testTransformToXrechnungOmitsUnsetValidationLanguage(): void
    {
        $client = $this->client(new Response(200, ['Content-Type' => 'application/xml'], '<Invoice/>'));

        $client->transformToXrechnung(new File('%PDF', 'scan.pdf'), '08111-00234-45');

        self::assertStringNotContainsString('validationLanguage', (string) $this->lastRequest()->getBody());
    }

    public function testTransformMakesOneRequestOn429AndThrows(): void
    {
        $limited = static fn (): Response => self::jsonResponse(
            ['title' => 'Too Many Requests', 'status' => 429, 'errorCode' => 4019],
            429,
            ['Retry-After' => '3'],
        );
        $client = $this->client($limited(), $limited());
        $scan = new File('%PDF', 'scan.pdf');

        foreach ([
            static fn () => $client->transformToZugferd($scan),
            static fn () => $client->transformToXrechnung($scan, '08111-00234-45'),
        ] as $call) {
            try {
                $call();
                self::fail('Expected TooManyRequestsException');
            } catch (TooManyRequestsException $e) {
                self::assertSame(429, $e->statusCode);
                self::assertSame(3, $e->retryAfter);
                self::assertSame(4019, $e->errorCode);
            }
        }

        self::assertSame([], $this->sleeps);
        self::assertCount(2, $this->history);
        self::assertSame('https://api.invoicexml.com/v1/transform/to/zugferd', (string) $this->history[0]['request']->getUri());
        self::assertSame('https://api.invoicexml.com/v1/transform/to/xrechnung', (string) $this->history[1]['request']->getUri());
    }

    public function testTransformToXrechnungRefusesABlankBuyerReference(): void
    {
        $client = $this->client();
        $scan = new File('%PDF', 'scan.pdf');

        foreach (['', '   '] as $buyerReference) {
            try {
                $client->transformToXrechnung($scan, $buyerReference);
                self::fail('Expected InvalidArgumentException');
            } catch (\InvalidArgumentException) {
                self::assertSame([], $this->history);
            }
        }

        // The parameter is typed string, so PHP itself refuses null.
        $this->expectException(\TypeError::class);
        $client->transformToXrechnung($scan, null);
    }

    public function testExtractJsonReturnsInvoiceEnvelope(): void
    {
        $client = $this->client(self::jsonResponse(['invoice' => self::invoice()]));

        $result = $client->extractJson(new File('%PDF', 'in.pdf'));

        self::assertSame('https://api.invoicexml.com/v1/extract/json', (string) $this->lastRequest()->getUri());
        self::assertSame(self::invoice(), $result['invoice']);
    }

    public function testExtractJsonReturnsThePaymentAccounts(): void
    {
        $accounts = [
            ['paymentAccountIdentifier' => 'DE89370400440532013000', 'paymentAccountName' => 'Acme Engineering GmbH', 'bic' => 'COBADEFFXXX'],
            ['paymentAccountIdentifier' => 'DE75512108001245126199'],
        ];
        $client = $this->client(self::jsonResponse(['invoice' => self::invoice() + ['paymentDetails' => ['paymentMeansCode' => 58, 'paymentAccounts' => $accounts]]]));

        $result = $client->extractJson(new File('%PDF', 'in.pdf'));

        self::assertSame($accounts, $result['invoice']['paymentDetails']['paymentAccounts']);
    }

    public function testParseJsonUploadsThePdfAndMapsConfidenceAndLanguage(): void
    {
        $confidence = [
            'overall' => 0.9,
            'areas' => ['sellerIdentification' => 0.98, 'buyerIdentification' => 0.95, 'taxCalculation' => 0.9, 'lineItems' => 0.75],
        ];
        $client = $this->client(self::jsonResponse(['invoice' => self::invoice(), 'confidence' => $confidence, 'language' => 'de']));

        $result = $client->parseJson(new File('%PDF-1.7 scan', 'rechnung.pdf'));

        $request = $this->lastRequest();
        $body = (string) $request->getBody();
        self::assertSame('POST', $request->getMethod());
        self::assertSame('https://api.invoicexml.com/v1/parse/json', (string) $request->getUri());
        self::assertStringStartsWith('multipart/form-data; boundary=', $request->getHeaderLine('Content-Type'));
        self::assertStringContainsString("name=\"file\"; filename=\"rechnung.pdf\"\r\nContent-Type: application/pdf\r\n\r\n%PDF-1.7 scan\r\n", $body);
        self::assertSame(1, substr_count($body, 'form-data; name="'));

        self::assertSame(['invoice' => self::invoice(), 'confidence' => $confidence, 'language' => 'de'], $result);
    }

    public function testParseJsonWithoutConfidenceOrLanguageReturnsNulls(): void
    {
        $client = $this->client(self::jsonResponse(['invoice' => self::invoice()]));

        $result = $client->parseJson(new File('%PDF', 'in.pdf'));

        self::assertSame(['invoice' => self::invoice(), 'confidence' => null, 'language' => null], $result);
    }

    public function testParseJsonReturnsWholeNumberScoresAsFloats(): void
    {
        $client = $this->client(self::jsonResponse(['invoice' => self::invoice(), 'confidence' => [
            'overall' => 1,
            'areas' => ['sellerIdentification' => 1, 'buyerIdentification' => null, 'taxCalculation' => 0, 'lineItems' => 0.5],
        ]]));

        $result = $client->parseJson(new File('%PDF', 'in.pdf'));

        self::assertSame(
            ['overall' => 1.0, 'areas' => ['sellerIdentification' => 1.0, 'buyerIdentification' => null, 'taxCalculation' => 0.0, 'lineItems' => 0.5]],
            $result['confidence'],
        );
    }

    public function testParseJsonMakesOneRequestOn429AndThrows(): void
    {
        $client = $this->client(
            self::jsonResponse(['title' => 'Too Many Requests', 'status' => 429, 'errorCode' => 4019], 429, ['Retry-After' => '3']),
            self::jsonResponse(['invoice' => self::invoice()]),
        );

        try {
            $client->parseJson(new File('%PDF', 'in.pdf'));
            self::fail('Expected TooManyRequestsException');
        } catch (TooManyRequestsException $e) {
            self::assertSame(429, $e->statusCode);
            self::assertSame(3, $e->retryAfter);
            self::assertSame(4019, $e->errorCode);
        }

        self::assertSame([], $this->sleeps);
        self::assertCount(1, $this->history);
    }

    public function testRefusedParseThrowsApiException(): void
    {
        $client = $this->client(self::jsonResponse([
            'title' => 'Invalid file',
            'status' => 400,
            'detail' => 'The uploaded file is not a readable PDF.',
            'errorCode' => 4007,
        ], 400, ['Content-Type' => 'application/problem+json']));

        try {
            $client->parseJson(new File('not a pdf', 'in.pdf'));
            self::fail('Expected ApiException');
        } catch (ApiException $e) {
            self::assertSame(400, $e->statusCode);
            self::assertSame(4007, $e->errorCode);
            self::assertSame('Invalid file', $e->title);
            self::assertSame('The uploaded file is not a readable PDF.', $e->detail);
        }
    }

    public function testExtractAttachmentsReturnsZip(): void
    {
        $name = 'in-attachments.zip';
        $client = $this->client(new Response(200, [
            'Content-Type' => 'application/zip',
            'Content-Disposition' => "attachment; filename=\"{$name}\"",
        ], "PK\x03\x04"));

        $file = $client->extractAttachments(new File('%PDF', 'in.pdf'));

        self::assertSame('https://api.invoicexml.com/v1/extract/attachments', (string) $this->lastRequest()->getUri());
        self::assertSame($name, $file->filename);
        self::assertSame('application/zip', $file->contentType);
    }

    public function testExtractMetaUploadsAnyFileAndReturnsTheMeta(): void
    {
        $meta = [
            'type' => 'hybrid-pdf',
            'isEInvoice' => true,
            'syntax' => 'cii',
            'profile' => 'en16931',
            'customizationId' => 'urn:cen.eu:en16931:2017',
            'validateWith' => '/v1/validate/zugferd',
            'hasAttachments' => false,
        ];
        $client = $this->client(self::jsonResponse($meta));

        $result = $client->extractMeta(new File('%PDF-1.7 hybrid', 'scan.bin'));

        $request = $this->lastRequest();
        $body = (string) $request->getBody();
        self::assertSame('POST', $request->getMethod());
        self::assertSame('https://api.invoicexml.com/v1/extract/meta', (string) $request->getUri());
        self::assertStringStartsWith('multipart/form-data; boundary=', $request->getHeaderLine('Content-Type'));
        self::assertStringContainsString("name=\"file\"; filename=\"scan.bin\"\r\nContent-Type: application/pdf\r\n\r\n%PDF-1.7 hybrid\r\n", $body);
        self::assertSame(1, substr_count($body, 'form-data; name="'));
        self::assertSame($meta, $result);
    }

    public function testExtractMetaReturnsNullsForAFileThatIsNoEInvoice(): void
    {
        $meta = [
            'type' => 'other',
            'isEInvoice' => false,
            'syntax' => null,
            'profile' => null,
            'customizationId' => null,
            'validateWith' => null,
            'hasAttachments' => false,
        ];
        $client = $this->client(self::jsonResponse($meta));

        $result = $client->extractMeta(new File("\x89PNG\r\n", 'photo.png'));

        self::assertStringContainsString(
            "filename=\"photo.png\"\r\nContent-Type: application/octet-stream\r\n",
            (string) $this->lastRequest()->getBody(),
        );
        self::assertSame($meta, $result);
    }

    public function testExtractMetaRetriesAfter429(): void
    {
        $meta = [
            'type' => 'xml',
            'isEInvoice' => true,
            'syntax' => 'ubl',
            'profile' => 'xrechnung',
            'customizationId' => 'urn:cen.eu:en16931:2017#compliant#urn:xeinkauf.de:kosit:xrechnung_3.0',
            'validateWith' => '/v1/validate/xrechnung',
            'hasAttachments' => true,
        ];
        $client = $this->client(
            self::jsonResponse(['status' => 429, 'errorCode' => 4019], 429, ['Retry-After' => '2']),
            self::jsonResponse($meta),
        );

        $result = $client->extractMeta(new File('<Invoice/>', 'in.xml'));

        self::assertSame([2], $this->sleeps);
        self::assertCount(2, $this->history);
        self::assertSame($meta, $result);
    }

    public function testUnicodeFilenameIsDecoded(): void
    {
        $client = $this->client(new Response(200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => "attachment; filename=\"Rechnung-M_ller.pdf\"; filename*=UTF-8''Rechnung-M%C3%BCller.pdf",
        ], '%PDF'));

        self::assertSame('Rechnung-Müller.pdf', $client->createZugferd(self::invoice())->filename);
    }

    public function testRetriesAfter429AndHonoursRetryAfter(): void
    {
        $client = $this->client(
            self::jsonResponse(['status' => 429, 'errorCode' => 4019], 429, ['Retry-After' => '7']),
            self::pdfResponse(),
        );

        $file = $client->createZugferd(self::invoice());

        self::assertSame([7], $this->sleeps);
        self::assertCount(2, $this->history);
        self::assertSame(
            (string) $this->history[0]['request']->getBody(),
            (string) $this->history[1]['request']->getBody(),
        );
        self::assertSame('%PDF-1.7 test', $file->contents);
    }

    public function testRenderConvertAndReportRetryAfter429(): void
    {
        $limited = static fn (): Response => self::jsonResponse(['status' => 429, 'errorCode' => 4019], 429, ['Retry-After' => '1']);
        $client = $this->client(
            $limited(),
            self::pdfResponse(),
            $limited(),
            new Response(200, ['Content-Type' => 'application/xml'], '<Invoice/>'),
            $limited(),
            new Response(200, ['Content-Type' => 'application/pdf', 'X-Invoice-Valid' => 'true'], '%PDF-1.7 report'),
        );

        $client->renderXmlToPdf(new File('<x/>', 'a.xml'));
        $client->convertZugferdToUbl(new File('%PDF', 'a.pdf'));
        $client->validateZugferdReport(new File('%PDF', 'a.pdf'));

        self::assertSame([1, 1, 1], $this->sleeps);
        self::assertSame(
            [
                '/v1/render/xml/to/pdf',
                '/v1/render/xml/to/pdf',
                '/v1/convert/zugferd/to/ubl',
                '/v1/convert/zugferd/to/ubl',
                '/v1/validate/zugferd/report',
                '/v1/validate/zugferd/report',
            ],
            array_map(static fn (array $entry): string => $entry['request']->getUri()->getPath(), $this->history),
        );
    }

    public function testThrowsTooManyRequestsWhenRetriesAreUsedUp(): void
    {
        $limited = static fn (): Response => self::jsonResponse(
            ['title' => 'Too Many Requests', 'status' => 429, 'detail' => 'Retry later.', 'errorCode' => 4019],
            429,
            ['Retry-After' => '3'],
        );
        $client = $this->client($limited(), $limited(), $limited(), $limited());

        try {
            $client->validateXrechnung(new File('<Invoice/>', 'x.xml'));
            self::fail('Expected TooManyRequestsException');
        } catch (TooManyRequestsException $e) {
            self::assertSame(429, $e->statusCode);
            self::assertSame(3, $e->retryAfter);
            self::assertSame(4019, $e->errorCode);
        }

        self::assertSame([3, 3, 3], $this->sleeps);
        self::assertCount(4, $this->history);
    }

    public function testRetriesCanBeDisabled(): void
    {
        $stack = HandlerStack::create(new MockHandler([self::jsonResponse(['status' => 429], 429, ['Retry-After' => '5'])]));
        $client = new Client('k', new GuzzleClient(['handler' => $stack]), maxRetries: 0);

        $this->expectException(TooManyRequestsException::class);
        $client->createZugferd(self::invoice());
    }

    public function testUnauthorizedWithNonJsonBody(): void
    {
        $client = $this->client(new Response(401, [], 'Unauthorized'));

        try {
            $client->createZugferd(self::invoice());
            self::fail('Expected ApiException');
        } catch (ApiException $e) {
            self::assertSame(401, $e->statusCode);
            self::assertSame('Unauthorized', $e->detail);
            self::assertNull($e->errorCode);
            self::assertSame([], $e->errors);
        }
    }

    public function testCustomBaseUrl(): void
    {
        $stack = HandlerStack::create(new MockHandler([self::pdfResponse()]));
        $history = [];
        $stack->push(Middleware::history($history));
        $client = new Client('k', new GuzzleClient(['handler' => $stack]), baseUrl: 'https://staging.example.test/');

        $client->createZugferd(self::invoice());

        self::assertSame('https://staging.example.test/v1/create/zugferd', (string) $history[0]['request']->getUri());
    }

    public function testEmptyApiKeyIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Client(' ');
    }

    public function testMissingUploadPathIsRejected(): void
    {
        $client = $this->client();

        $this->expectException(\InvalidArgumentException::class);
        $client->validateZugferd('/does/not/exist.pdf');
    }
}
