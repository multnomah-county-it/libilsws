<?php

declare(strict_types=1);

namespace Libilsws\Tests\Unit;

use Libilsws\Libilsws;
use PHPMailer\PHPMailer\Exception as MailerException;
use PHPMailer\PHPMailer\PHPMailer;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

class LibilswsTest extends TestCase
{
    private string $dummyYamlPath;

    protected function setUp(): void
    {
        // 1. Create a safe, temporary location for our dummy config
        $this->dummyYamlPath = sys_get_temp_dir() . '/dummy_ilsws_config_' . bin2hex(random_bytes(8)) . '.yaml';
        // 2. Write the minimum required configuration to pass validation
        $yamlContent = <<<YAML
ilsws:
  hostname: api.example.com
  port: 443
  webapp: symws
  username: test_user
  password: test_password
  client_id: test_client
  app_id: test_app
  timeout: 10
  connection_timeout: 5
  max_search_count: 50
  user_privilege_override: ALLOW
symphony:
  validate_catalog_fields: false
  validate_patron_indexes: false
  template_path: /tmp
  template_cache: false
smtp:
  smtp_host: smtp.example.com
  smtp_port: 587
  smtp_from: library@example.com
  smtp_fromname: Multnomah Library
  smtp_allowhtml: true
debug:
  config: false
  connect: false
  query: false
  update: false
  register: false
YAML;

        file_put_contents($this->dummyYamlPath, $yamlContent);
    }

    protected function tearDown(): void
    {
        // 3. Clean up the dummy config after every test
        if (file_exists($this->dummyYamlPath)) {
            unlink($this->dummyYamlPath);
        }
    }

    public function testConstructorLoadsYamlProperly(): void
    {
        $ilsws = new Libilsws($this->dummyYamlPath);

        // Assert the base URL was built correctly from the config
        $this->assertEquals('https://api.example.com:443/symws', $ilsws->baseUrl);
        $this->assertEquals('test_client', $ilsws->config['ilsws']['client_id']);
    }

    public function testConstructorThrowsExceptionOnMissingFile(): void
    {
        $this->expectException(\Exception::class);

        // Redirect error_log to the null device to keep test output clean
        $nullDevice = DIRECTORY_SEPARATOR === '\\' ? 'nul' : '/dev/null';
        $originalLog = ini_set('error_log', $nullDevice);

        try {
            new Libilsws('/path/to/nowhere.yaml');
        } finally {
            // Restore the original error_log setting
            if ($originalLog !== false) {
                ini_set('error_log', $originalLog);
            }
        }
    }

    public function testGetPatronAttributesMapsFieldsProperly(): void
    {
        // 1. Create a partial mock, overriding ONLY the sendGet method
        $ilswsMock = $this->getMockBuilder(Libilsws::class)
            ->setConstructorArgs([$this->dummyYamlPath])
            ->onlyMethods(['sendGet'])
            ->getMock();

        // 2. Define the exact fake JSON array the API *would* return
        $fakeApiResponse = [
            'key' => '1234567',
            'fields' => [
                'firstName' => 'John',
                'lastName' => 'Doe',
                'barcode' => ['key' => '12345678901234'],
                'library' => ['key' => 'MAIN'],
                'standing' => ['key' => 'OK'],
                'address1' => [
                    [
                        'fields' => [
                            'code' => ['key' => 'EMAIL'],
                            'data' => 'johndoe@example.com'
                        ]
                    ],
                    [
                        'fields' => [
                            'code' => ['key' => 'CITY/STATE'],
                            'data' => 'Portland, OR'
                        ]
                    ],
                    [
                        'fields' => [
                            'code' => ['key' => 'ZIP'],
                            'data' => '97209'
                        ]
                    ]
                ]
            ]
        ];

        // 3. Program the mock to intercept sendGet and return the fake data
        // Use a valid 36-character UUID format for the fake token
        $fakeToken = '12345678-1234-1234-1234-123456789012';

        $ilswsMock->expects($this->once())
            ->method('sendGet')
            ->with(
                $this->stringContains('/user/patron/key/1234567'), // Verify the right URL was built
                $this->equalTo($fakeToken)
            )
            ->willReturn($fakeApiResponse);

        // 4. Execute the actual method using the valid fake token
        $attributes = $ilswsMock->getPatronAttributes($fakeToken, '1234567');

        // 5. Assert the method correctly extracted and mapped the complex array structure
        $this->assertEquals('John', $attributes['firstName']);
        $this->assertEquals('Doe', $attributes['lastName']);
        $this->assertEquals('MAIN', $attributes['library']);
        $this->assertEquals('johndoe@example.com', $attributes['email']);
        $this->assertEquals('Portland', $attributes['city']);
        $this->assertEquals('OR', $attributes['state']);
        $this->assertEquals('97209', $attributes['zip']);
        $this->assertEquals('John Doe', $attributes['displayName']);
    }

    public function testErrorMessageParsesJsonAndStatusCodes(): void
    {
        // Trigger autoloader to load src/Libilsws.php where APIException is defined
        $ilsws = new Libilsws($this->dummyYamlPath);
        $exception = new \Libilsws\APIException();

        // 1. Test parsing of valid JSON error format from SirsiDynix API
        $jsonError = json_encode([
            'messageList' => [
                ['message' => 'The patron barcode is already in use.']
            ]
        ]);
        $result = $exception->errorMessage($jsonError, 400);
        $this->assertEquals('HTTP 400: Bad Request - The patron barcode is already in use.', $result);

        // 2. Test plain text fallback when JSON is invalid
        $plainError = 'Raw database connection timeout';
        $result2 = $exception->errorMessage($plainError, 500);
        $this->assertEquals(
            'HTTP 500: SirsiDynix Web Services unavailable - Raw database connection timeout',
            $result2
        );

        // 3. Test empty input fallback with unauthorized code
        $result3 = $exception->errorMessage('', 401);
        $this->assertEquals('HTTP 401: Unauthorized - ', $result3);
    }

    public function testGetExpirationCalculatesDatesCorrectly(): void
    {
        $ilsws = new Libilsws($this->dummyYamlPath);

        // 1. Test null returns null
        $this->assertNull($ilsws->getExpiration(null));

        // 2. Test 0 returns null
        $this->assertNull($ilsws->getExpiration(0));

        // 3. Test positive number of days calculates future date correctly
        $today = date('Y-m-d');
        $expectedFutureDate = date('Y-m-d', strtotime($today . " + 30 day"));
        $this->assertEquals($expectedFutureDate, $ilsws->getExpiration(30));
    }

    public function testUpdatePatronPreservesAddressFieldsFromGetPatronAttributes(): void
    {
        $sampleYamlContent = file_get_contents(__DIR__ . '/../../libilsws.yaml.sample');
        $sampleYamlContent = str_replace(
            ['HOSTNAME', 'PORT', 'WEBAPP_NAME'],
            ['api.example.com', '443', 'symws'],
            $sampleYamlContent
        );
        $tempYamlPath = sys_get_temp_dir() . '/test_sample_' . bin2hex(random_bytes(8)) . '.yaml';
        file_put_contents($tempYamlPath, $sampleYamlContent);

        try {
            $ilswsMock = $this->getMockBuilder(Libilsws::class)
                ->setConstructorArgs([$tempYamlPath])
                ->onlyMethods(['sendGet', 'sendQuery'])
                ->getMock();

            $ilswsMock->method('sendGet')->willReturn([
                'fields' => [
                    ['name' => 'library', 'type' => 'resource', 'uri' => '/policy/library'],
                    ['name' => 'profile', 'type' => 'resource', 'uri' => '/policy/patronProfile'],
                    ['name' => 'language', 'type' => 'resource', 'uri' => '/policy/patronLanguage'],
                    ['name' => 'firstName', 'type' => 'string', 'min' => 1, 'max' => 40],
                    ['name' => 'middleName', 'type' => 'string', 'min' => 0, 'max' => 40],
                    ['name' => 'lastName', 'type' => 'string', 'min' => 1, 'max' => 40],
                    ['name' => 'birthDate', 'type' => 'date'],
                    ['name' => 'category01', 'type' => 'resource', 'uri' => '/policy/patronCategory01'],
                    ['name' => 'category02', 'type' => 'resource', 'uri' => '/policy/patronCategory02'],
                    ['name' => 'category03', 'type' => 'resource', 'uri' => '/policy/patronCategory03'],
                    ['name' => 'category05', 'type' => 'resource', 'uri' => '/policy/patronCategory05'],
                    ['name' => 'category06', 'type' => 'resource', 'uri' => '/policy/patronCategory06'],
                    ['name' => 'category11', 'type' => 'string', 'min' => 0, 'max' => 10],
                    ['name' => 'category12', 'type' => 'string', 'min' => 0, 'max' => 10],
                    ['name' => 'category13', 'type' => 'string', 'min' => 0, 'max' => 10],
                ]
            ]);

            $fakeToken = '12345678-1234-1234-1234-123456789012';
            $patronKey = '1234567';

            // Input shaped like getPatronAttributes() output
            $patronInput = [
                'firstName' => 'John',
                'lastName' => 'Doe',
                'city' => 'Portland',
                'state' => 'OR',
                'zip' => '97209',
                'email' => 'johndoe@example.com',
                'telephone' => '215-534-6820',
                'category02' => 'TEXT',
                'profile' => 'ONLINE',
            ];

            // Handle sendQuery calls for updatePatron
            $ilswsMock->expects($this->once())
                ->method('sendQuery')
                ->willReturnCallback(function ($url, $token, $data = null, $method = 'GET') use ($patronKey) {
                    if (str_contains($url, '/policy/patron/description')) {
                        return ['fields' => []];
                    }

                    if (str_contains($url, "/user/patron/key/{$patronKey}") && $method === 'PUT') {
                        $parsedData = json_decode($data, true);
                        $address1 = $parsedData['fields']['address1'] ?? [];

                        $zipField = current(array_filter(
                            $address1,
                            fn($item) => ($item['fields']['code']['key'] ?? null) === 'ZIP'
                        ));
                        $cityStateField = current(array_filter(
                            $address1,
                            fn($item) => ($item['fields']['code']['key'] ?? null) === 'CITY/STATE'
                        ));

                        $this->assertNotEmpty($zipField, 'ZIP field should be present in address1');
                        $this->assertEquals('97209', $zipField['fields']['data'] ?? null);
                        $this->assertNotEmpty($cityStateField, 'CITY/STATE field should be present in address1');
                        $this->assertEquals('Portland, OR', $cityStateField['fields']['data'] ?? null);

                        return ['resource' => '/user/patron', 'key' => $patronKey];
                    }

                    return [];
                });

            $response = $ilswsMock->updatePatron($patronInput, $fakeToken, $patronKey, 1);
            $this->assertEquals($patronKey, $response['key']);
        } finally {
            if (file_exists($tempYamlPath)) {
                unlink($tempYamlPath);
            }
        }
    }

    /**
     * Builds a Libilsws mock whose Symphony calls succeed without network access.
     */
    private function registerPatronMock(): Libilsws
    {
        $config = Yaml::parseFile($this->dummyYamlPath);
        $config['debug']['fields'] = false;
        $config['symphony']['new_fields'] = [
            'lastName' => ['required' => true],
            'firstName' => ['required' => false],
            'street' => ['required' => false],
            'EMAIL' => ['required' => false, 'type' => 'address'],
        ];
        file_put_contents($this->dummyYamlPath, Yaml::dump($config, 4));

        $mock = $this->getMockBuilder(Libilsws::class)
            ->setConstructorArgs([$this->dummyYamlPath])
            ->onlyMethods(['describePatron', 'sendQuery', 'changeBarcode', 'emailTemplate', 'deletePatron'])
            ->getMock();

        $mock->method('describePatron')->willReturn(['fields' => [
            ['name' => 'lastName', 'type' => 'string', 'min' => 1, 'max' => 128],
            ['name' => 'firstName', 'type' => 'string', 'min' => 1, 'max' => 128],
            ['name' => 'street', 'type' => 'string', 'min' => 1, 'max' => 128],
            ['name' => 'EMAIL', 'type' => 'string', 'min' => 1, 'max' => 128],
        ]]);
        $mock->method('sendQuery')->willReturn(['key' => '123456']);
        $mock->method('changeBarcode')->willReturn(1);

        return $mock;
    }

    public function testRegisterPatronWithoutTemplateSkipsEmail(): void
    {
        $ilsws = $this->registerPatronMock();
        $ilsws->expects($this->never())->method('emailTemplate');
        $ilsws->expects($this->never())->method('deletePatron');

        $response = $ilsws->registerPatron(
            ['lastName' => 'Example Org', 'firstName' => 'Pat', 'street' => '1 Main St', 'EMAIL' => 'org@example.com'],
            str_repeat('a', 36),
            1,
            ['role' => 'STAFF', 'clientId' => 'TestClient']
        );

        $this->assertSame('123456', $response['key']);
    }

    public function testRegisterPatronRejectsMalformedTemplate(): void
    {
        $ilsws = $this->registerPatronMock();
        $ilsws->expects($this->never())->method('sendQuery');

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('Invalid template');

        $ilsws->registerPatron(
            ['lastName' => 'Example Org', 'firstName' => 'Pat', 'street' => '1 Main St', 'EMAIL' => 'org@example.com'],
            str_repeat('a', 36),
            1,
            ['role' => 'STAFF', 'clientId' => 'TestClient', 'template' => 'not a template']
        );
    }

    public function testRegisterPatronRejectsZeroTemplate(): void
    {
        $ilsws = $this->registerPatronMock();
        $ilsws->expects($this->never())->method('sendQuery');

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('Invalid template');

        $ilsws->registerPatron(
            ['lastName' => 'Example Org', 'firstName' => 'Pat', 'street' => '1 Main St', 'EMAIL' => 'org@example.com'],
            str_repeat('a', 36),
            1,
            ['role' => 'STAFF', 'clientId' => 'TestClient', 'template' => '0']
        );
    }

    public function testLibilswsDoesNotUseDeprecatedCurlClose(): void
    {
        $source = file_get_contents(__DIR__ . '/../../src/Libilsws.php');
        $this->assertNotFalse($source);
        $this->assertDoesNotMatchRegularExpression('/\bcurl_close\s*\(/', $source);
    }

    public function testEmailTemplateRendersTwigAndSendsViaMailer(): void
    {
        $ilsws = new Libilsws($this->dummyYamlPath);
        $this->assertTrue($ilsws->config['smtp']['smtp_allowhtml']);
        $ilsws->config['symphony']['template_path'] = __DIR__ . '/../../templates';
        $ilsws->config['smtp']['smtp_replyto'] = 'reply@example.com';

        $mailerMock = $this->getMockBuilder(PHPMailer::class)
            ->setConstructorArgs([true])
            ->onlyMethods(['send'])
            ->getMock();
        $mailerMock->expects($this->once())->method('send')->willReturn(true);
        $ilsws->setMailer($mailerMock);

        $result = $ilsws->emailTemplate(
            ['barcode' => '21168000000001'],
            'library@example.com',
            'patron@example.com',
            'Welcome to the library!',
            'registration_email.html.twig.en'
        );

        $this->assertSame(1, $result);
        $this->assertSame('Welcome to the library!', $mailerMock->Subject);
        $this->assertStringContainsString('21168000000001', $mailerMock->Body);
        $this->assertStringContainsString('Welcome to Multnomah County Library!', $mailerMock->Body);
        $this->assertSame(
            'Welcome to Multnomah County Library. Your card number is 21168000000001',
            $mailerMock->AltBody
        );
        $this->assertSame('library@example.com', $mailerMock->From);
        $this->assertSame('Multnomah Library', $mailerMock->FromName);
        $this->assertSame([['patron@example.com', '']], $mailerMock->getToAddresses());
        $this->assertSame([['reply@example.com', '']], $mailerMock->getReplyToAddresses());
        $this->assertSame('text/html', $mailerMock->ContentType);
    }

    public function testEmailTemplateReturnsZeroOnMailerException(): void
    {
        $ilsws = new Libilsws($this->dummyYamlPath);
        $ilsws->config['symphony']['template_path'] = __DIR__ . '/../../templates';

        $mailerMock = $this->getMockBuilder(PHPMailer::class)
            ->setConstructorArgs([true])
            ->onlyMethods(['send'])
            ->getMock();
        $mailerMock->expects($this->once())
            ->method('send')
            ->willThrowException(new MailerException('SMTP connect failed'));
        $ilsws->setMailer($mailerMock);

        $nullDevice = DIRECTORY_SEPARATOR === '\\' ? 'nul' : '/dev/null';
        $originalLog = ini_set('error_log', $nullDevice);

        try {
            $result = $ilsws->emailTemplate(
                ['barcode' => '21168000000001'],
                'library@example.com',
                'patron@example.com',
                'Welcome!',
                'registration_email.html.twig.en'
            );
        } finally {
            if ($originalLog !== false) {
                ini_set('error_log', $originalLog);
            }
        }

        $this->assertSame(0, $result);
    }

    public function testEmailTemplateHandlesAllowHtmlStringAndFalseValues(): void
    {
        $ilsws = new Libilsws($this->dummyYamlPath);
        $ilsws->config['symphony']['template_path'] = __DIR__ . '/../../templates';

        $mailerMock = $this->getMockBuilder(PHPMailer::class)
            ->setConstructorArgs([true])
            ->onlyMethods(['send'])
            ->getMock();
        $mailerMock->expects($this->exactly(2))->method('send')->willReturn(true);
        $ilsws->setMailer($mailerMock);

        $ilsws->config['smtp']['smtp_allowhtml'] = 'true';
        $result = $ilsws->emailTemplate(
            ['barcode' => '21168000000001'],
            'library@example.com',
            'patron@example.com',
            'Welcome!',
            'registration_email.html.twig.en'
        );
        $this->assertSame(1, $result);
        $this->assertSame('text/html', $mailerMock->ContentType);

        $ilsws->config['smtp']['smtp_allowhtml'] = false;
        $result = $ilsws->emailTemplate(
            ['barcode' => '21168000000001'],
            'library@example.com',
            'patron@example.com',
            'Welcome!',
            'registration_email.html.twig.en'
        );
        $this->assertSame(1, $result);
        $this->assertSame('text/plain', $mailerMock->ContentType);
    }

    public function testEmailTemplatePreSendBuildsMultipartMimeAndPreservesContentTypeOnReuse(): void
    {
        $ilsws = new Libilsws($this->dummyYamlPath);
        $this->assertTrue($ilsws->config['smtp']['smtp_allowhtml']);
        $ilsws->config['symphony']['template_path'] = __DIR__ . '/../../templates';

        $mailerMock = $this->getMockBuilder(PHPMailer::class)
            ->setConstructorArgs([true])
            ->onlyMethods(['postSend'])
            ->getMock();
        $mailerMock->expects($this->exactly(2))->method('postSend')->willReturn(true);
        $ilsws->setMailer($mailerMock);

        $result = $ilsws->emailTemplate(
            ['barcode' => '21168000000001'],
            'library@example.com',
            'patron@example.com',
            'Welcome to the library!',
            'registration_email.html.twig.en'
        );

        $this->assertSame(1, $result);
        $this->assertSame('text/html', $mailerMock->ContentType);
        $mimeMessage = $mailerMock->getSentMIMEMessage();
        $this->assertStringContainsString('Content-Type: multipart/alternative', $mimeMessage);
        $this->assertStringContainsString('Welcome to Multnomah County Library!', $mimeMessage);
        $this->assertStringContainsString('Your card number is 21168000000001', $mimeMessage);

        unset($ilsws->config['smtp']['smtp_allowhtml']);
        $secondResult = $ilsws->emailTemplate(
            ['barcode' => '21168000000002'],
            'library@example.com',
            'patron2@example.com',
            'Second message',
            'registration_email.html.twig.en'
        );

        $this->assertSame(1, $secondResult);
        $this->assertSame('text/html', $mailerMock->ContentType);
        $this->assertSame([['patron2@example.com', '']], $mailerMock->getToAddresses());
        $secondMimeMessage = $mailerMock->getSentMIMEMessage();
        $this->assertStringContainsString('Content-Type: multipart/alternative', $secondMimeMessage);
        $this->assertStringContainsString('Subject: Second message', $secondMimeMessage);
        $this->assertStringContainsString('Your card number is 21168000000002', $secondMimeMessage);
        $this->assertStringNotContainsString('21168000000001', $secondMimeMessage);
    }
}
