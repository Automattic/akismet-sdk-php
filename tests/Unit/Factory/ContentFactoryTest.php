<?php
/**
 * Tests for ContentFactory.
 *
 * @package Automattic\Akismet
 */

declare(strict_types=1);

namespace Automattic\Akismet\Tests\Unit\Factory;

use Automattic\Akismet\DTO\Content;
use Automattic\Akismet\Enum\CheckResponse;
use Automattic\Akismet\Enum\ContentType;
use Automattic\Akismet\Exception\ValidationException;
use Automattic\Akismet\Factory\ContentFactory;
use Automattic\Akismet\Validator\InputValidator;
use DateTimeImmutable;
use GuzzleHttp\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;

#[CoversClass( ContentFactory::class )]
#[UsesClass( CheckResponse::class )]
#[UsesClass( Content::class )]
#[UsesClass( InputValidator::class )]
#[UsesClass( ValidationException::class )]
final class ContentFactoryTest extends TestCase {

	public function testFromRequestExtractsBasicInfo(): void {
		$request = $this->createRequest(
			serverParams: [ 'REMOTE_ADDR' => '192.168.1.100' ],
			headers: [
				'User-Agent' => 'Mozilla/5.0 Test Browser',
				'Referer'    => 'https://google.com/search',
			],
		);

		$content = ContentFactory::fromRequest( $request );

		$this->assertSame( '192.168.1.100', $content->userIp );
		$this->assertSame( 'Mozilla/5.0 Test Browser', $content->userAgent );
		$this->assertSame( 'https://google.com/search', $content->referrer );
	}

	/**
	 * Proxies append the address that connected to them, so the visitor
	 * controls everything left of the last trusted hop.
	 *
	 * @return array<string, array{string, string, array<string>, string}>
	 */
	public static function forwardedIpProvider(): array {
		return [
			'leftmost entry is spoofed'            => [ '10.0.0.1', '203.0.113.9, 198.51.100.7', [ '10.0.0.1' ], '198.51.100.7' ],
			'IPv4 CIDR'                            => [ '10.0.0.1', '203.0.113.9, 198.51.100.7, 10.1.2.3', [ '10.0.0.0/8' ], '198.51.100.7' ],
			'IPv4 CIDR with partial-byte prefix'   => [ '10.0.0.1', '203.0.113.9, 172.32.0.5, 172.31.0.5', [ '10.0.0.1', '172.16.0.0/12' ], '172.32.0.5' ],
			'explicit /32'                         => [ '10.0.0.1', '198.51.100.7', [ '10.0.0.1/32' ], '198.51.100.7' ],
			'IPv6 CIDR with unbracketed hops'      => [ '2001:db8::1', '203.0.113.9, 2001:db9::7, 2001:db8::5', [ '2001:db8::/32' ], '2001:db9::7' ],
			'IPv6 range never matches IPv4 bytes'  => [ '2001:db8::1', '203.0.113.9, 32.1.13.184', [ '2001:db8::/32' ], '32.1.13.184' ],
			'IPv4-mapped peer and hop'             => [ '::ffff:10.0.0.1', '::ffff:198.51.100.7', [ '10.0.0.0/8' ], '198.51.100.7' ],
			'IPv4-mapped CIDR'                     => [ '10.0.0.200', '203.0.113.9, 10.0.1.5', [ '::ffff:10.0.0.0/120' ], '10.0.1.5' ],
			'bare IPv6 entry is a single host'     => [ '2001:db8::1', '2001:db8::2', [ '2001:db8::1' ], '2001:db8::2' ],
			'untrusted IPv4-mapped peer'           => [ '::ffff:192.0.2.1', '198.51.100.7', [], '192.0.2.1' ],
			'wildcard trusts only the peer'        => [ '10.0.0.1', '203.0.113.9, 198.51.100.7', [ '*' ], '198.51.100.7' ],
			'wildcard does not trust further hops' => [ '10.0.0.1', '198.51.100.7, 10.0.0.2', [ '*' ], '10.0.0.2' ],
			'strips IPv4 port'                     => [ '10.0.0.1', '198.51.100.7:4711', [ '10.0.0.1' ], '198.51.100.7' ],
			'strips bracketed IPv6 port'           => [ '10.0.0.1', '[2001:db8::7]:443', [ '10.0.0.1' ], '2001:db8::7' ],
			'skips malformed entries'              => [ '10.0.0.1', '198.51.100.7, unknown, , 10.0.0.2', [ '10.0.0.1', '10.0.0.2' ], '198.51.100.7' ],
			'all hops trusted returns leftmost'    => [ '10.0.0.1', '10.0.0.3, 10.0.0.2', [ '10.0.0.0/8' ], '10.0.0.3' ],
			'untrusted peer ignores the header'    => [ '192.0.2.1', '198.51.100.7', [ '10.0.0.1' ], '192.0.2.1' ],
			'no trusted proxies ignores header'    => [ '10.0.0.1', '198.51.100.7', [], '10.0.0.1' ],
			'only malformed entries uses peer'     => [ '10.0.0.1', 'unknown', [ '10.0.0.1' ], '10.0.0.1' ],
		];
	}

	/**
	 * @param array<string> $trustedProxies
	 */
	#[DataProvider( 'forwardedIpProvider' )]
	public function testFromRequestResolvesClientIpFromForwardedFor(
		string $remoteAddr,
		string $forwardedFor,
		array $trustedProxies,
		string $expected,
	): void {
		$request = $this->createRequest(
			serverParams: [ 'REMOTE_ADDR' => $remoteAddr ],
			headers: [ 'X-Forwarded-For' => $forwardedFor ],
		);

		$content = ContentFactory::fromRequest( $request, trustedProxies: $trustedProxies );

		$this->assertSame( $expected, $content->userIp );
	}

	/**
	 * These headers carry no hop chain, so a proxy that doesn't set them passes a
	 * visitor's value straight through.
	 */
	public function testFromRequestIgnoresSingleValueIpHeaders(): void {
		$request = $this->createRequest(
			serverParams: [ 'REMOTE_ADDR' => '10.0.0.1' ],
			headers: [
				'X-Real-IP'        => '203.0.113.9',
				'CF-Connecting-IP' => '203.0.113.9',
				'True-Client-IP'   => '203.0.113.9',
			],
		);

		$content = ContentFactory::fromRequest( $request, trustedProxies: [ '10.0.0.1' ] );

		$this->assertSame( '10.0.0.1', $content->userIp );
	}

	public function testFromRequestUserIpOverridesForwardedFor(): void {
		$request = $this->createRequest(
			serverParams: [ 'REMOTE_ADDR' => '10.0.0.1' ],
			headers: [ 'X-Forwarded-For' => '198.51.100.7' ],
		);

		$content = ContentFactory::fromRequest( $request, trustedProxies: [ '10.0.0.1' ], userIp: '192.0.2.44' );

		$this->assertSame( '192.0.2.44', $content->userIp );
	}

	public function testFromRequestEmptyUserIpFallsBackToForwardedFor(): void {
		$request = $this->createRequest(
			serverParams: [ 'REMOTE_ADDR' => '10.0.0.1' ],
			headers: [ 'X-Forwarded-For' => '198.51.100.7' ],
		);

		$content = ContentFactory::fromRequest( $request, trustedProxies: [ '10.0.0.1' ], userIp: '' );

		$this->assertSame( '198.51.100.7', $content->userIp );
	}

	/**
	 * @return array<string, array{array<string>}>
	 */
	public static function missingRemoteAddrProvider(): array {
		return [
			'no trusted proxies' => [ [] ],
			'wildcard'           => [ [ '*' ] ],
		];
	}

	/**
	 * @param array<string> $trustedProxies
	 */
	#[DataProvider( 'missingRemoteAddrProvider' )]
	public function testFromRequestWithoutRemoteAddrThrows( array $trustedProxies ): void {
		$request = $this->createRequest(
			serverParams: [],
			headers: [ 'X-Forwarded-For' => '198.51.100.7' ],
		);

		$this->expectException( ValidationException::class );

		ContentFactory::fromRequest( $request, trustedProxies: $trustedProxies );
	}

	/**
	 * @return array<string, array{mixed}>
	 */
	public static function invalidTrustedProxyProvider(): array {
		return [
			'not an IP'                => [ 'not-an-ip' ],
			'IPv4 prefix > 32'         => [ '10.0.0.0/33' ],
			'IPv6 prefix > 128'        => [ '2001:db8::/129' ],
			'IPv4-mapped prefix < 96'  => [ '::ffff:10.0.0.0/8' ],
			'negative prefix'          => [ '10.0.0.0/-1' ],
			'empty prefix'             => [ '10.0.0.0/' ],
			'non-string entry'         => [ 5 ],
			'nested array, no warning' => [ [ '10.0.0.1' ] ],
		];
	}

	#[DataProvider( 'invalidTrustedProxyProvider' )]
	public function testFromRequestRejectsInvalidTrustedProxy( mixed $entry ): void {
		$request = $this->createRequest(
			serverParams: [ 'REMOTE_ADDR' => '10.0.0.1' ],
			headers: [],
		);

		$this->expectException( ValidationException::class );

		ContentFactory::fromRequest( $request, trustedProxies: [ $entry ] );
	}

	public function testFromRequestPassesFields(): void {
		$request = $this->createRequest(
			serverParams: [ 'REMOTE_ADDR' => '192.168.1.1' ],
			headers: [ 'User-Agent' => 'Test Browser' ],
		);

		$date = new DateTimeImmutable( '2024-01-15T10:30:00Z' );

		$content = ContentFactory::fromRequest(
			request: $request,
			body: 'Test message content',
			authorName: 'John Doe',
			authorEmail: 'john@example.com',
			authorUrl: 'https://john.example.com',
			type: ContentType::ContactForm,
			permalink: 'https://example.com/contact',
			dateGmt: $date,
			userRole: 'guest',
			recheckReason: 'manual review',
			honeypotFieldName: 'website',
			honeypotFieldValue: '',
			callback: 'https://example.com/webhook',
			blogLang: 'en',
			contextValues: [ 'contact-form' ],
			classify: true,
			blogCharset: 'UTF-8',
		);

		$this->assertSame( 'Test message content', $content->body );
		$this->assertSame( 'John Doe', $content->authorName );
		$this->assertSame( 'john@example.com', $content->authorEmail );
		$this->assertSame( 'https://john.example.com', $content->authorUrl );
		$this->assertSame( ContentType::ContactForm, $content->type );
		$this->assertSame( 'https://example.com/contact', $content->permalink );
		$this->assertSame( $date, $content->dateGmt );
		$this->assertSame( 'guest', $content->userRole );
		$this->assertSame( 'manual review', $content->recheckReason );
		$this->assertSame( 'website', $content->honeypotFieldName );
		$this->assertSame( 'https://example.com/webhook', $content->toArray()['callback'] );
		$this->assertSame( 'en', $content->blogLang );
		$this->assertSame( [ 'contact-form' ], $content->contextValues );
		$this->assertTrue( $content->classify );
		$this->assertSame( 'UTF-8', $content->blogCharset );
	}

	public function testFromRequestPassesContext(): void {
		$request = $this->createRequest(
			serverParams: [ 'REMOTE_ADDR' => '192.168.1.1' ],
			headers: [],
		);

		$content = ContentFactory::fromRequest(
			request: $request,
			context: 'sidebar-widget',
		);

		$this->assertSame( 'sidebar-widget', $content->context );
	}

	public function testFromRequestSendsOnlyRequestServerVariables(): void {
		$request = $this->createRequest(
			serverParams: [
				'REMOTE_ADDR'          => '192.168.1.1',
				'HTTP_ACCEPT_LANGUAGE' => 'en-US,en;q=0.9',
				'REQUEST_URI'          => '/contact?invite=s3cret#done',
				'DOCUMENT_URI'         => '/index.php',
				'SERVER_NAME'          => 'example.com',
				'SERVER_SOFTWARE'      => 'nginx/1.25.3',
				'DB_PASSWORD'          => 'hunter2',
				'APP_KEY'              => 'base64:abc',
				'PHP_AUTH_USER'        => 'admin',
				'PHP_AUTH_PW'          => 'secret_password',
			],
			headers: [],
		);

		$content = ContentFactory::fromRequest( $request );

		$this->assertSame(
			[
				'REMOTE_ADDR'          => '192.168.1.1',
				'HTTP_ACCEPT_LANGUAGE' => 'en-US,en;q=0.9',
				'REQUEST_URI'          => '/contact',
				'DOCUMENT_URI'         => '/index.php',
			],
			$content->serverVariables
		);
	}

	/**
	 * Regression test for the reproduction in AKISMET-1194.
	 */
	public function testFromRequestBehindProxyNeitherSpoofsIpNorLeaksSecrets(): void {
		$request = $this->createRequest(
			serverParams: [
				'REMOTE_ADDR'          => '10.0.0.1',
				'HTTP_X_FORWARDED_FOR' => '203.0.113.9, 198.51.100.7',
				'HTTP_AUTHORIZATION'   => 'Bearer s3cret',
				'DB_PASSWORD'          => 'hunter2',
			],
			headers: [ 'X-Forwarded-For' => '203.0.113.9, 198.51.100.7' ],
		);

		$array = ContentFactory::fromRequest( $request, body: 'hi', trustedProxies: [ '10.0.0.1' ] )->toArray();

		$this->assertSame( '198.51.100.7', $array['user_ip'] );
		$this->assertArrayNotHasKey( 'HTTP_AUTHORIZATION', $array );
		$this->assertArrayNotHasKey( 'DB_PASSWORD', $array );
	}

	public function testFromArrayWithCamelCaseKeys(): void {
		$data = [
			'userIp'      => '192.168.1.1',
			'userAgent'   => 'Test Browser',
			'body'        => 'Test content',
			'authorName'  => 'Jane Doe',
			'authorEmail' => 'jane@example.com',
			'type'        => 'contact-form',
		];

		$content = ContentFactory::fromArray( $data );

		$this->assertSame( '192.168.1.1', $content->userIp );
		$this->assertSame( 'Test Browser', $content->userAgent );
		$this->assertSame( 'Test content', $content->body );
		$this->assertSame( 'Jane Doe', $content->authorName );
		$this->assertSame( 'jane@example.com', $content->authorEmail );
		$this->assertSame( ContentType::ContactForm, $content->type );
	}

	public function testFromArrayWithSnakeCaseKeys(): void {
		$data = [
			'user_ip'              => '192.168.1.1',
			'user_agent'           => 'Test Browser',
			'comment_content'      => 'Test content',
			'comment_author'       => 'Jane Doe',
			'comment_author_email' => 'jane@example.com',
			'comment_author_url'   => 'https://jane.example.com',
		];

		$content = ContentFactory::fromArray( $data );

		$this->assertSame( '192.168.1.1', $content->userIp );
		$this->assertSame( 'Test Browser', $content->userAgent );
		$this->assertSame( 'Test content', $content->body );
		$this->assertSame( 'Jane Doe', $content->authorName );
		$this->assertSame( 'jane@example.com', $content->authorEmail );
		$this->assertSame( 'https://jane.example.com', $content->authorUrl );
	}

	/**
	 * Key aliases and precedence: each row adds keys to a minimal array and
	 * checks one property.
	 *
	 * @return array<string, array{array<string, mixed>, string, mixed}>
	 */
	public static function fromArrayKeyProvider(): array {
		return [
			'legacy content key'            => [ [ 'content' => 'Legacy' ], 'body', 'Legacy' ],
			'comment_content key'           => [ [ 'comment_content' => 'Wire' ], 'body', 'Wire' ],
			'body beats content'            => [
				[
					'body'    => 'New',
					'content' => 'Legacy',
				],
				'body',
				'New',
			],
			'content beats comment_content' => [
				[
					'content'         => 'Legacy',
					'comment_content' => 'Wire',
				],
				'body',
				'Legacy',
			],
			'non-string body falls through' => [
				[
					'body'            => 12345,
					'comment_content' => 'Fallback',
				],
				'body',
				'Fallback',
			],
			'context key'                   => [ [ 'context' => 'footer-form' ], 'context', 'footer-form' ],
			'comment_context key'           => [ [ 'comment_context' => 'footer-form' ], 'context', 'footer-form' ],
			'custom type string'            => [ [ 'type' => 'custom-type-not-in-enum' ], 'type', 'custom-type-not-in-enum' ],
			'enum type'                     => [ [ 'type' => ContentType::Signup ], 'type', ContentType::Signup ],
			'comment_type key'              => [ [ 'comment_type' => 'contact-form' ], 'type', ContentType::ContactForm ],
			'type beats comment_type'       => [
				[
					'type'         => 'forum-post',
					'comment_type' => 'contact-form',
				],
				'type',
				ContentType::ForumPost,
			],
			'honeypot_field_value key'      => [
				[
					'honeypotFieldName'    => 'website_url',
					'honeypot_field_value' => 'bot-input',
				],
				'honeypotFieldValue',
				'bot-input',
			],
			'empty date is null'            => [ [ 'dateGmt' => '' ], 'dateGmt', null ],
			'non-string date is null'       => [ [ 'dateGmt' => 42 ], 'dateGmt', null ],
		];
	}

	/**
	 * @param array<string, mixed> $data
	 */
	#[DataProvider( 'fromArrayKeyProvider' )]
	public function testFromArrayReadsKey( array $data, string $property, mixed $expected ): void {
		$content = ContentFactory::fromArray( [ 'userIp' => '192.168.1.1' ] + $data );

		$this->assertSame( $expected, $content->$property );
	}

	public function testFromArrayReadsRequestFields(): void {
		$content = ContentFactory::fromArray(
			[
				'user_ip'         => '192.168.1.1',
				'blog_lang'       => 'en, fr_ca',
				'blog_charset'    => 'UTF-8',
				'comment_context' => [ 'contact-form', 'pricing-page' ],
				'classify'        => '1',
			]
		);

		$this->assertSame( 'en, fr_ca', $content->blogLang );
		$this->assertSame( 'UTF-8', $content->blogCharset );
		$this->assertSame( [ 'contact-form', 'pricing-page' ], $content->contextValues );
		$this->assertTrue( $content->classify );
	}

	public function testFromArrayReadsCamelCaseRequestFields(): void {
		$content = ContentFactory::fromArray(
			[
				'userIp'        => '192.168.1.1',
				'blogLang'      => 'en',
				'blogCharset'   => 'UTF-8',
				'contextValues' => [ 'contact-form' ],
				'classify'      => true,
			]
		);

		$this->assertSame( 'en', $content->blogLang );
		$this->assertSame( 'UTF-8', $content->blogCharset );
		$this->assertSame( [ 'contact-form' ], $content->contextValues );
		$this->assertTrue( $content->classify );
	}

	/**
	 * @return array<string, array{0: mixed, 1: bool}>
	 */
	public static function classifyAcceptedValues(): array {
		return [
			'bool true'      => [ true, true ],
			'bool false'     => [ false, false ],
			'int 1'          => [ 1, true ],
			'int 0'          => [ 0, false ],
			'string "1"'     => [ '1', true ],
			'string "0"'     => [ '0', false ],
			'string "true"'  => [ 'true', true ],
			'string "false"' => [ 'false', false ],
			'string "TRUE"'  => [ 'TRUE', true ],
			'string "False"' => [ 'False', false ],
			'missing key'    => [ '__MISSING__', false ],
		];
	}

	#[DataProvider( 'classifyAcceptedValues' )]
	public function testFromArrayAcceptsClassifyValues( mixed $input, bool $expected ): void {
		$data = [ 'user_ip' => '192.168.1.1' ];
		if ( $input !== '__MISSING__' ) {
			$data['classify'] = $input;
		}

		$content = ContentFactory::fromArray( $data );

		$this->assertSame( $expected, $content->classify );
	}

	/**
	 * @return array<string, array{0: mixed}>
	 */
	public static function classifyRejectedValues(): array {
		return [
			'unknown int'    => [ 2 ],
			'unknown string' => [ 'yes' ],
			'whitespace'     => [ 'true ' ],
			'float'          => [ 1.0 ],
			'array'          => [ [ 'enabled' ] ],
		];
	}

	#[DataProvider( 'classifyRejectedValues' )]
	public function testFromArrayRejectsBogusClassify( mixed $input ): void {
		$this->expectException( ValidationException::class );

		ContentFactory::fromArray(
			[
				'user_ip'  => '192.168.1.1',
				'classify' => $input,
			]
		);
	}

	public function testFromArrayPropagatesContextValuesValidation(): void {
		// Factory must not silently filter non-string entries; Content's validator
		// is the single source of truth and should surface the bad input.
		$this->expectException( ValidationException::class );
		$this->expectExceptionMessageMatches( '/contextValues/' );

		ContentFactory::fromArray(
			[
				'user_ip'         => '192.168.1.1',
				'comment_context' => [ 'contact-form', 123 ],
			]
		);
	}

	public function testFromArrayReadsFeedbackFields(): void {
		$camelCase = ContentFactory::fromArray(
			[
				'userIp'               => '192.168.1.1',
				'reporter'             => 'admin-user',
				'commentCheckResponse' => 'true',
			]
		);

		$this->assertSame( 'admin-user', $camelCase->reporter );
		$this->assertSame( CheckResponse::Spam, $camelCase->commentCheckResponse );

		$snakeCase = ContentFactory::fromArray(
			[
				'user_ip'                => '192.168.1.1',
				'reporter'               => 'moderator',
				'comment_check_response' => 'false',
			]
		);

		$this->assertSame( 'moderator', $snakeCase->reporter );
		$this->assertSame( CheckResponse::Ham, $snakeCase->commentCheckResponse );
	}

	public function testFromArrayAcceptsIso8601DateStrings(): void {
		$data = [
			'userIp'          => '192.168.1.1',
			'dateGmt'         => '2024-01-15T10:30:00+00:00',
			'postModifiedGmt' => '2024-02-20T14:00:00+00:00',
		];

		$content = ContentFactory::fromArray( $data );

		$this->assertNotNull( $content->dateGmt );
		$this->assertSame( '2024-01-15T10:30:00+00:00', $content->dateGmt->format( 'c' ) );
		$this->assertNotNull( $content->postModifiedGmt );
		$this->assertSame( '2024-02-20T14:00:00+00:00', $content->postModifiedGmt->format( 'c' ) );
	}

	public function testFromArrayThrowsOnInvalidDateStrings(): void {
		$this->expectException( ValidationException::class );
		$this->expectExceptionMessage( 'dateGmt' );

		ContentFactory::fromArray(
			[
				'userIp'  => '192.168.1.1',
				'dateGmt' => 'not-a-date',
			]
		);
	}

	public function testFromArrayRoundTripsAllFields(): void {
		$date         = new DateTimeImmutable( '2024-06-15T12:00:00+00:00' );
		$postModified = new DateTimeImmutable( '2024-06-10T08:30:00+00:00' );

		$original = new Content(
			userIp: '203.0.113.42',
			userAgent: 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7)',
			body: 'This is a test comment with all fields populated.',
			authorName: 'Jane Smith',
			authorEmail: 'jane@example.com',
			authorUrl: 'https://jane.example.com',
			type: ContentType::ContactForm,
			permalink: 'https://example.com/blog/post-123',
			referrer: 'https://google.com/search?q=example',
			dateGmt: $date,
			postModifiedGmt: $postModified,
			parentId: '456',
			userRole: 'subscriber',
			recheckReason: 'edit',
			honeypotFieldName: 'website_url',
			honeypotFieldValue: 'bot-filled',
			context: 'sidebar-widget',
			reporter: 'admin',
			commentCheckResponse: CheckResponse::Spam,
			callback: 'https://example.com/webhook',
		);

		$array         = $original->toArray();
		$reconstructed = ContentFactory::fromArray( $array );

		$this->assertSame( $original->userIp, $reconstructed->userIp );
		$this->assertSame( $original->userAgent, $reconstructed->userAgent );
		$this->assertSame( $original->body, $reconstructed->body );
		$this->assertSame( $original->authorName, $reconstructed->authorName );
		$this->assertSame( $original->authorEmail, $reconstructed->authorEmail );
		$this->assertSame( $original->authorUrl, $reconstructed->authorUrl );
		$this->assertSame( ContentType::ContactForm, $reconstructed->type );
		$this->assertSame( $original->permalink, $reconstructed->permalink );
		$this->assertSame( $original->referrer, $reconstructed->referrer );
		$this->assertNotNull( $reconstructed->dateGmt );
		$this->assertSame( $date->format( 'c' ), $reconstructed->dateGmt->format( 'c' ) );
		$this->assertNotNull( $reconstructed->postModifiedGmt );
		$this->assertSame( $postModified->format( 'c' ), $reconstructed->postModifiedGmt->format( 'c' ) );
		$this->assertSame( $original->parentId, $reconstructed->parentId );
		$this->assertSame( $original->userRole, $reconstructed->userRole );
		$this->assertSame( $original->recheckReason, $reconstructed->recheckReason );
		$this->assertSame( $original->honeypotFieldName, $reconstructed->honeypotFieldName );
		$this->assertSame( $original->honeypotFieldValue, $reconstructed->honeypotFieldValue );
		$this->assertSame( $original->context, $reconstructed->context );
		$this->assertSame( $original->reporter, $reconstructed->reporter );
		$this->assertSame( CheckResponse::Spam, $reconstructed->commentCheckResponse );
		$this->assertSame( $original->callback, $reconstructed->callback );
	}

	public function testFromArrayWithEmptyArrayThrowsValidation(): void {
		$this->expectException( ValidationException::class );
		$this->expectExceptionMessage( 'userIp' );

		ContentFactory::fromArray( [] );
	}

	/**
	 * @param array<string, mixed>  $serverParams Server parameters.
	 * @param array<string, string> $headers      HTTP headers.
	 */
	private function createRequest( array $serverParams, array $headers ): ServerRequestInterface {
		return new ServerRequest( 'POST', '/', $headers, null, '1.1', $serverParams );
	}
}
