<?php
declare(strict_types=1);

namespace Luolongfei\Tests\Libs;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Luolongfei\Libs\Connector\MessageGateway;
use Luolongfei\Libs\MessageServices\Bark;
use Luolongfei\Libs\MessageServices\Mail;
use Luolongfei\Libs\MessageServices\Pushplus;
use Luolongfei\Libs\MessageServices\ServerChan;
use Luolongfei\Libs\MessageServices\TelegramBot;
use Luolongfei\Libs\MessageServices\WeChat;
use Luolongfei\Tests\TestCase;
use PHPMailer\PHPMailer\PHPMailer;

final class FakeBody
{
    public function __construct(private readonly string $contents)
    {
    }

    public function getContents(): string
    {
        return $this->contents;
    }

    public function __toString(): string
    {
        return $this->contents;
    }
}

final class FakeResponse
{
    public function __construct(private readonly string $contents)
    {
    }

    public function getBody(): FakeBody
    {
        return new FakeBody($this->contents);
    }
}

final class RecordingClient
{
    public array $calls = [];

    public function __construct(private readonly string $responseBody)
    {
    }

    public function post(string $url, array $options): FakeResponse
    {
        $this->calls[] = ['method' => 'post', 'url' => $url, 'options' => $options];

        return new FakeResponse($this->responseBody);
    }
}

final class MessageServicesTest extends TestCase
{
    public function testMessageGatewayHelpersWork(): void
    {
        $gateway = new class extends MessageGateway {
            public function send(string $content, string $subject = '', int $type = 1, array $data = [], ?string $recipient = null, ...$params)
            {
                return true;
            }
        };

        $this->assertSame('Hello world', $gateway->genMessageContent(['world'], 'Hello %s'));
        $this->assertSame('a<br>b', $gateway->newLine2Br("a\nb"));

        $footer = '';
        $gateway->setCommonFooter($footer, "\n", false);
        $this->assertSame('', $footer);
    }

    public function testMailHelpersReturnExpectedValues(): void
    {
        $mail = $this->makeWithoutConstructor(Mail::class);

        [$host, $secure, $port] = $mail->getBasicMailConf('user@outlook.com');

        $this->assertSame('smtp.office365.com', $host);
        $this->assertSame(PHPMailer::ENCRYPTION_STARTTLS, $secure);
        $this->assertSame(587, $port);
        $this->assertStringContainsString('alpha.tk', $mail->genDomainStatusHtml(['alpha.tk' => 5]));
    }

    public function testBarkHelpersParseKeyAndFormatDomainStatus(): void
    {
        $bark = $this->makeWithoutConstructor(Bark::class);

        $this->assertSame('abc', $bark->parseBarkKey('https://api.day.app/abc/hello'));
        $this->assertStringContainsString('alpha.tk', $bark->genDomainStatusText(['alpha.tk' => 2]));
    }

    public function testPushplusSendUsesHttpsEndpoint(): void
    {
        $pushplus = $this->makeWithoutConstructor(Pushplus::class);
        $client = new RecordingClient('{"code":200}');

        $this->setProperty($pushplus, 'sendKey', 'push-token');
        $this->setProperty($pushplus, 'client', $client);

        $this->assertTrue($pushplus->send('Body', 'Subject'));
        $this->assertSame(Pushplus::API_URL, $client->calls[0]['url']);
        $this->assertSame('push-token', $client->calls[0]['options']['form_params']['token']);
    }

    public function testServerChanSendUsesExpectedEndpoint(): void
    {
        $serverChan = $this->makeWithoutConstructor(ServerChan::class);
        $client = new RecordingClient('{"code":0}');

        $this->setProperty($serverChan, 'sendKey', 'send-key');
        $this->setProperty($serverChan, 'client', $client);

        $this->assertTrue($serverChan->send('Body', 'Subject'));
        $this->assertStringContainsString('https://sctapi.ftqq.com/send-key.send', $client->calls[0]['url']);
    }

    public function testServerChanSendRoutesMaxAndSc3EndpointsAndPreservesCase(): void
    {
        $cases = [
            [
                'sendKey' => '  scx-12345-AbCdEfGhIjKlMnOpQrStUvWx  ',
                'expectedUrl' => 'https://12345.max.ft07.com/scx-12345-AbCdEfGhIjKlMnOpQrStUvWx.send',
            ],
            [
                'sendKey' => 'scx-12345678901234567890-TokenCase',
                'expectedUrl' => 'https://12345678901234567890.max.ft07.com/scx-12345678901234567890-TokenCase.send',
            ],
            [
                'sendKey' => 'sctp12345tAbCdEf',
                'expectedUrl' => 'https://12345.push.ft07.com/send/sctp12345tAbCdEf.send',
            ],
            [
                'sendKey' => 'SCT12345TAbCdEf',
                'expectedUrl' => 'https://sctapi.ftqq.com/SCT12345TAbCdEf.send',
            ],
            [
                'sendKey' => 'SCX-12345-AbCdEf',
                'expectedUrl' => 'https://sctapi.ftqq.com/SCX-12345-AbCdEf.send',
            ],
        ];

        foreach ($cases as $case) {
            $serverChan = $this->makeWithoutConstructor(ServerChan::class);
            $client = new RecordingClient('{"code":0}');

            $this->setProperty($serverChan, 'sendKey', $case['sendKey']);
            $this->setProperty($serverChan, 'client', $client);

            $this->assertTrue($serverChan->send("Body\nLine2", 'Subject'));
            $this->assertCount(1, $client->calls);
            $this->assertSame('post', $client->calls[0]['method']);
            $this->assertSame($case['expectedUrl'], $client->calls[0]['url']);
            $this->assertSame('Subject', $client->calls[0]['options']['form_params']['title']);
            $this->assertSame("Body\n\nLine2", $client->calls[0]['options']['form_params']['desp']);
        }
    }

    public function testServerChanRejectsInvalidMaxAndSc3KeysWithoutFallbackOrLeak(): void
    {
        $invalidKeys = [
            '',
            '   ',
            'scx-0-abc',
            'scx-abc-def',
            'scx-1-',
            'scx-1',
            'scx-0123-abc',
            'scx-123456789012345678901-abc',
            'sctpabc',
            'sctp12345',
        ];

        foreach ($invalidKeys as $invalidKey) {
            $serverChan = $this->makeWithoutConstructor(ServerChan::class);
            $client = new RecordingClient('{"code":0}');

            $this->setProperty($serverChan, 'sendKey', $invalidKey);
            $this->setProperty($serverChan, 'client', $client);

            try {
                $serverChan->buildEndpointUrl($invalidKey);
                $this->fail(sprintf('Expected InvalidArgumentException for key: %s', $invalidKey));
            } catch (\InvalidArgumentException $e) {
                if (trim($invalidKey) !== '') {
                    $this->assertStringNotContainsString($invalidKey, $e->getMessage());
                }
            }

            ob_start();
            try {
                $result = $serverChan->send('Body', 'Subject');
            } finally {
                $output = (string) ob_get_clean();
            }

            $this->assertFalse($result);
            $this->assertCount(0, $client->calls);
            if (trim($invalidKey) !== '') {
                $this->assertStringNotContainsString($invalidKey, $output);
            }
            $this->assertStringNotContainsString('sctapi.ftqq.com', $output);
        }
    }

    public function testServerChanSendWithGuzzleMockVerifiesRequestUrlHeadersAndPayload(): void
    {
        $history = [];
        $mock = new MockHandler([
            new Response(200, ['Content-Type' => 'application/json'], '{"code":0,"message":"","data":{}}'),
        ]);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));

        $serverChan = $this->makeWithoutConstructor(ServerChan::class);
        $this->setProperty($serverChan, 'sendKey', 'scx-12345-AbCdEfGhIjKlMnOpQrStUvWx');
        $this->setProperty($serverChan, 'client', new Client(['handler' => $stack]));

        $this->assertTrue($serverChan->send("Line1\nLine2", 'Alert Title'));
        $this->assertCount(1, $history);

        $request = $history[0]['request'];
        $this->assertSame('POST', $request->getMethod());
        $this->assertSame(
            'https://12345.max.ft07.com/scx-12345-AbCdEfGhIjKlMnOpQrStUvWx.send',
            (string) $request->getUri()
        );
        $this->assertStringContainsString('application/x-www-form-urlencoded', $request->getHeaderLine('Content-Type'));

        parse_str((string) $request->getBody(), $payload);
        $this->assertSame('Alert Title', $payload['title']);
        $this->assertSame("Line1\n\nLine2", $payload['desp']);
    }

    public function testServerChanRedactsSendKeyWhenClientThrows(): void
    {
        $sendKey = 'scx-12345-AbCdEfGhIjKlMnOpQrStUvWx';
        $serverChan = $this->makeWithoutConstructor(ServerChan::class);
        $throwingClient = new class {
            public function post(string $url, array $options): FakeResponse
            {
                throw new \RuntimeException(sprintf('POST %s failed with 500', $url));
            }
        };

        $this->setProperty($serverChan, 'sendKey', $sendKey);
        $this->setProperty($serverChan, 'client', $throwingClient);

        ob_start();
        try {
            $result = $serverChan->send('Body', 'Subject');
        } finally {
            $output = (string) ob_get_clean();
        }

        $this->assertFalse($result);
        $this->assertStringNotContainsString($sendKey, $output);
        $this->assertStringContainsString('***', $output);
    }

    public function testTelegramBotEscapesMarkdownV2AndPreservesLinks(): void
    {
        $telegram = $this->makeWithoutConstructor(TelegramBot::class);
        $client = new RecordingClient('{"ok":true}');

        $this->setProperty($telegram, 'chatID', '123456');
        $this->setProperty($telegram, 'token', 'bot-token');
        $this->setProperty($telegram, 'host', 'api.telegram.org');
        $this->setProperty($telegram, 'client', $client);

        $message = "Release notes:\n* item\nraw \\ slash\n[example](http://example.com/path?a=1)";
        $this->assertTrue($telegram->send($message, 'Subject'));

        $call = $client->calls[0];
        $text = $call['options']['form_params']['text'];

        $this->assertSame('MarkdownV2', $call['options']['form_params']['parse_mode']);
        $this->assertStringContainsString('Subject', $text);
        $this->assertStringContainsString('\* item', $text);
        $this->assertStringContainsString('raw \\\\ slash', $text);
        $this->assertStringContainsString('[example](http://example.com/path?a=1)', $text);
    }

    public function testTelegramBotPreservesProjectMarkdownFormatting(): void
    {
        $telegram = $this->makeWithoutConstructor(TelegramBot::class);
        $client = new RecordingClient('{"ok":true}');

        $this->setProperty($telegram, 'chatID', '123456');
        $this->setProperty($telegram, 'token', 'bot-token');
        $this->setProperty($telegram, 'host', 'api.telegram.org');
        $this->setProperty($telegram, 'client', $client);

        $this->assertTrue($telegram->send('', '', 3, [
            'username' => 'tester@example.com',
            'domainStatusArr' => ['alpha.tk' => 5],
        ]));

        $text = $client->calls[0]['options']['form_params']['text'];

        $this->assertStringContainsString('[alpha.tk](http://alpha.tk)', $text);
        $this->assertStringContainsString('*5*', $text);
        $this->assertStringNotContainsString('\*5\*', $text);
    }

    public function testTelegramHelperMethodsParseHostAndTables(): void
    {
        $telegram = new TelegramBot();

        $this->assertSame('api.telegram.org', $this->invokeMethod($telegram, 'getTelegramHost'));
        $rows = $telegram->getMarkDownRawArr("| A | B |\n| 1 | 2 |");
        $this->assertSame([['A', 'B'], ['1', '2']], $rows);
    }

    public function testWeChatCacheReaderAndFormattingHelpersWork(): void
    {
        $weChat = $this->makeWithoutConstructor(WeChat::class);
        $cacheFile = ROOT_PATH . DS . 'tests' . DS . 'runtime' . DS . 'wechat_access_token.txt';
        file_put_contents($cacheFile, sprintf("WECHAT_ACCESS_TOKEN=token\nWECHAT_ACCESS_TOKEN_EXPIRES_AT=%s\n", time() + 300));

        $this->setProperty($weChat, 'accessTokenFile', $cacheFile);

        $this->assertSame('token', $this->invokeMethod($weChat, 'getAccessTokenCache'));
        $this->assertStringContainsString('alpha.tk', $weChat->genDomainStatusFullText('tester', ['alpha.tk' => 3]));
    }
}
