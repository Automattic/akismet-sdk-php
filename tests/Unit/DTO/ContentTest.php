<?php
/**
 * Tests for Content DTO.
 *
 * @package Automattic\Akismet
 */

declare(strict_types=1);

namespace Automattic\Akismet\Tests\Unit\DTO;

use Automattic\Akismet\DTO\Content;
use Automattic\Akismet\Enum\CheckResponse;
use Automattic\Akismet\Enum\ContentType;
use Automattic\Akismet\Exception\ValidationException;
use Automattic\Akismet\Validator\InputValidator;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass( Content::class )]
#[UsesClass( CheckResponse::class )]
#[UsesClass( InputValidator::class )]
#[UsesClass( ValidationException::class )]
final class ContentTest extends TestCase {

	public function testCreatesWithRequiredFields(): void {
		$content = new Content( userIp: '192.168.1.1' );

		$this->assertSame( '192.168.1.1', $content->userIp );
		$this->assertNull( $content->userAgent );
		$this->assertNull( $content->body );
	}

	public function testCreatesWithAllFields(): void {
		$date     = new DateTimeImmutable( '2024-01-15T10:30:00Z' );
		$postDate = new DateTimeImmutable( '2024-01-10T08:00:00Z' );

		$content = new Content(
			userIp: '192.168.1.1',
			userAgent: 'Mozilla/5.0',
			body: 'Test comment',
			authorName: 'John Doe',
			authorEmail: 'john@example.com',
			authorUrl: 'https://john.example.com',
			type: ContentType::Comment,
			permalink: 'https://example.com/post/123',
			referrer: 'https://google.com',
			dateGmt: $date,
			postModifiedGmt: $postDate,
			parentId: '456',
			userRole: 'subscriber',
			recheckReason: 'manual review',
			honeypotFieldName: 'website_url',
			honeypotFieldValue: '',
			serverVariables: [ 'HTTP_ACCEPT_LANGUAGE' => 'en-US' ],
		);

		$this->assertSame( '192.168.1.1', $content->userIp );
		$this->assertSame( 'Mozilla/5.0', $content->userAgent );
		$this->assertSame( 'Test comment', $content->body );
		$this->assertSame( 'John Doe', $content->authorName );
		$this->assertSame( 'john@example.com', $content->authorEmail );
		$this->assertSame( ContentType::Comment, $content->type );
	}

	public function testToArrayWithMinimalData(): void {
		$content = new Content( userIp: '192.168.1.1' );
		$array   = $content->toArray();

		$this->assertSame( [ 'user_ip' => '192.168.1.1' ], $array );
	}

	public function testToArrayWithAllFields(): void {
		$date = new DateTimeImmutable( '2024-01-15T10:30:00+00:00' );

		$content = new Content(
			userIp: '192.168.1.1',
			userAgent: 'Mozilla/5.0',
			body: 'Test comment',
			authorName: 'John Doe',
			authorEmail: 'john@example.com',
			authorUrl: 'https://john.example.com',
			type: ContentType::ContactForm,
			permalink: 'https://example.com/contact',
			referrer: 'https://google.com',
			dateGmt: $date,
			userRole: 'guest',
		);

		$array = $content->toArray();

		$this->assertSame( '192.168.1.1', $array['user_ip'] );
		$this->assertSame( 'Mozilla/5.0', $array['user_agent'] );
		$this->assertSame( 'Test comment', $array['comment_content'] );
		$this->assertSame( 'John Doe', $array['comment_author'] );
		$this->assertSame( 'john@example.com', $array['comment_author_email'] );
		$this->assertSame( 'https://john.example.com', $array['comment_author_url'] );
		$this->assertSame( 'contact-form', $array['comment_type'] );
		$this->assertSame( 'https://example.com/contact', $array['permalink'] );
		$this->assertSame( 'https://google.com', $array['referrer'] );
		$this->assertSame( 'guest', $array['user_role'] );
		$this->assertArrayHasKey( 'comment_date_gmt', $array );
	}

	public function testToArrayWithStringContentType(): void {
		$content = new Content(
			userIp: '192.168.1.1',
			type: 'custom-type',
		);

		$array = $content->toArray();
		$this->assertSame( 'custom-type', $array['comment_type'] );
	}

	public function testToArrayIncludesHoneypotField(): void {
		$content = new Content(
			userIp: '192.168.1.1',
			honeypotFieldName: 'website_url',
			honeypotFieldValue: 'spam-bot-filled-this',
		);

		$array = $content->toArray();

		$this->assertSame( 'website_url', $array['honeypot_field_name'] );
		$this->assertSame( 'spam-bot-filled-this', $array['website_url'] );
	}

	public function testToArrayServerVariablesDoNotOverwriteHoneypot(): void {
		$content = new Content(
			userIp: '192.168.1.1',
			honeypotFieldName: 'website_url',
			honeypotFieldValue: 'spam-bot-filled-this',
			serverVariables: [
				'website_url' => 'should-be-ignored',
			],
		);

		$array = $content->toArray();

		$this->assertSame( 'spam-bot-filled-this', $array['website_url'] );
	}

	public function testToArrayIncludesServerVariables(): void {
		$content = new Content(
			userIp: '192.168.1.1',
			serverVariables: [
				'HTTP_ACCEPT_LANGUAGE' => 'en-US,en;q=0.9',
				'HTTP_ACCEPT_ENCODING' => 'gzip, deflate',
			],
		);

		$array = $content->toArray();

		$this->assertSame( 'en-US,en;q=0.9', $array['HTTP_ACCEPT_LANGUAGE'] );
		$this->assertSame( 'gzip, deflate', $array['HTTP_ACCEPT_ENCODING'] );
	}

	/**
	 * @return array<string, array{string, string}>
	 */
	public static function optionalUrlOrEmailFieldProvider(): array {
		return [
			'authorEmail' => [ 'authorEmail', 'comment_author_email' ],
			'authorUrl'   => [ 'authorUrl', 'comment_author_url' ],
			'permalink'   => [ 'permalink', 'permalink' ],
			'callback'    => [ 'callback', 'callback' ],
		];
	}

	#[DataProvider( 'optionalUrlOrEmailFieldProvider' )]
	public function testNormalizesEmptyStringToNull( string $param, string $wireKey ): void {
		$content = new Content(
			...[
				'userIp' => '192.168.1.1',
				$param   => '',
			]
		);

		$this->assertNull( $content->$param );
		$this->assertArrayNotHasKey( $wireKey, $content->toArray() );
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function urlFieldProvider(): array {
		return [
			'authorUrl' => [ 'authorUrl' ],
			'permalink' => [ 'permalink' ],
			'callback'  => [ 'callback' ],
		];
	}

	#[DataProvider( 'urlFieldProvider' )]
	public function testValidatesUrlFields( string $param ): void {
		$this->expectException( ValidationException::class );
		$this->expectExceptionMessage( $param );

		new Content(
			...[
				'userIp' => '192.168.1.1',
				$param   => 'not-a-valid-url',
			]
		);
	}

	public function testAcceptsValidUrls(): void {
		$content = new Content(
			userIp: '192.168.1.1',
			authorUrl: 'https://example.com',
			permalink: 'https://example.com/post/123',
		);

		$this->assertSame( 'https://example.com', $content->authorUrl );
		$this->assertSame( 'https://example.com/post/123', $content->permalink );
	}

	public function testContextIncludedInToArray(): void {
		$content = new Content(
			userIp: '192.168.1.1',
			context: 'sidebar-widget',
		);

		$array = $content->toArray();

		$this->assertSame( 'sidebar-widget', $array['comment_context'] );
	}

	public function testRequestFieldsIncludedInToArray(): void {
		$content = new Content(
			userIp: '192.168.1.1',
			blogLang: 'en, fr_ca',
			blogCharset: 'UTF-8',
			contextValues: [ 'contact-form', 'pricing-page' ],
			classify: true,
		);

		$array = $content->toArray();

		$this->assertSame( 'en, fr_ca', $array['blog_lang'] );
		$this->assertSame( 'UTF-8', $array['blog_charset'] );
		$this->assertSame( [ 'contact-form', 'pricing-page' ], $array['comment_context'] );
		$this->assertSame( '1', $array['classify'] );
	}

	public function testContextValuesRejectsEmptyString(): void {
		$this->expectException( ValidationException::class );
		$this->expectExceptionMessageMatches( '/contextValues\[1\].*cannot be empty/' );

		new Content(
			userIp: '192.168.1.1',
			contextValues: [ 'contact-form', '' ],
		);
	}

	public function testContextValuesRejectsNonString(): void {
		$this->expectException( ValidationException::class );
		$this->expectExceptionMessageMatches( '/contextValues\[1\].*expected string, got int/' );

		/** @phpstan-ignore-next-line — deliberately bad input to verify the throw */
		new Content(
			userIp: '192.168.1.1',
			contextValues: [ 'contact-form', 123 ],
		);
	}

	public function testContextAndContextValuesCannotBothBeSet(): void {
		$this->expectException( ValidationException::class );
		$this->expectExceptionMessage( 'context' );

		new Content(
			userIp: '192.168.1.1',
			context: 'sidebar-widget',
			contextValues: [ 'contact-form' ],
		);
	}

	public function testContextValuesAloneSucceeds(): void {
		$content = new Content(
			userIp: '192.168.1.1',
			contextValues: [ 'contact-form' ],
		);

		$this->assertNull( $content->context );
		$this->assertSame( [ 'contact-form' ], $content->toArray()['comment_context'] );
	}

	public function testContextAloneSucceeds(): void {
		$content = new Content(
			userIp: '192.168.1.1',
			context: 'sidebar-widget',
		);

		$this->assertSame( [], $content->contextValues );
		$this->assertSame( 'sidebar-widget', $content->toArray()['comment_context'] );
	}

	public function testServerVariablesRejectsNonStringValue(): void {
		$this->expectException( ValidationException::class );
		$this->expectExceptionMessageMatches( '/serverVariables\[HTTP_X_FOO\].*expected string, got null/' );

		/** @phpstan-ignore-next-line — deliberately bad input to verify the throw */
		new Content(
			userIp: '192.168.1.1',
			serverVariables: [ 'HTTP_X_FOO' => null ],
		);
	}

	public function testHoneypotFieldNameStoredTrimmed(): void {
		$content = new Content(
			userIp: '192.168.1.1',
			honeypotFieldName: '  my_honeypot  ',
		);

		$this->assertSame( 'my_honeypot', $content->honeypotFieldName );
	}

	public function testContextNullOmittedFromToArray(): void {
		$content = new Content( userIp: '192.168.1.1' );

		$this->assertNull( $content->context );
		$this->assertArrayNotHasKey( 'comment_context', $content->toArray() );
	}

	public function testClassifyFalseOmittedFromToArray(): void {
		$content = new Content( userIp: '192.168.1.1' );

		$this->assertFalse( $content->classify );
		$this->assertArrayNotHasKey( 'classify', $content->toArray() );
	}

	public function testToArrayIncludesFeedbackFields(): void {
		$content = new Content(
			userIp: '192.168.1.1',
			reporter: 'admin-user',
			commentCheckResponse: 'true',
		);

		$array = $content->toArray();

		$this->assertSame( 'admin-user', $array['reporter'] );
		$this->assertSame( 'true', $array['comment_check_response'] );
	}

	public function testFeedbackFieldsNullByDefault(): void {
		$content = new Content( userIp: '192.168.1.1' );

		$this->assertNull( $content->reporter );
		$this->assertNull( $content->commentCheckResponse );
		$this->assertArrayNotHasKey( 'reporter', $content->toArray() );
		$this->assertArrayNotHasKey( 'comment_check_response', $content->toArray() );
	}

	public function testServerVariablesCannotOverrideFeedbackReservedKeys(): void {
		$content = new Content(
			userIp: '192.168.1.1',
			reporter: 'admin-user',
			commentCheckResponse: 'true',
			serverVariables: [
				'reporter'               => 'evil-user',
				'comment_check_response' => 'false',
			],
		);

		$array = $content->toArray();

		$this->assertSame( 'admin-user', $array['reporter'] );
		$this->assertSame( 'true', $array['comment_check_response'] );
	}

	public function testServerVariablesCannotOverrideReservedKeys(): void {
		$content = new Content(
			userIp: '192.168.1.1',
			userAgent: 'Mozilla/5.0',
			body: 'Legit comment',
			blogLang: 'en',
			blogCharset: 'UTF-8',
			contextValues: [ 'contact-form' ],
			classify: true,
			callback: 'https://example.com/webhook',
			serverVariables: [
				'callback'           => 'https://evil.com/hook',
				'user_ip'            => '10.0.0.1',
				'user_agent'         => 'EvilBot',
				'blog_lang'          => 'fr',
				'blog_lang[]'        => 'fr',
				'blog_charset'       => 'ISO-8859-1',
				'blog_charset[0]'    => 'ISO-8859-1',
				'comment_content'    => 'Buy cheap stuff',
				'comment_context'    => 'bad-context',
				'comment_context[]'  => 'bad-context',
				'comment_context[0]' => 'bad-context',
				'classify'           => '0',
				'classify[]'         => '0',
				'api_key'            => 'stolen-key',
				'blog'               => 'https://evil.com',
				'is_test'            => '0',
				'HTTP_ACCEPT'        => 'text/html',
				'REMOTE_ADDR'        => '172.16.0.1',
			],
		);

		$array = $content->toArray();

		// Reserved keys retain their original values.
		$this->assertSame( '192.168.1.1', $array['user_ip'] );
		$this->assertSame( 'Mozilla/5.0', $array['user_agent'] );
		$this->assertSame( 'en', $array['blog_lang'] );
		$this->assertSame( 'UTF-8', $array['blog_charset'] );
		$this->assertSame( 'Legit comment', $array['comment_content'] );
		$this->assertSame( [ 'contact-form' ], $array['comment_context'] );
		$this->assertSame( '1', $array['classify'] );
		$this->assertSame( 'https://example.com/webhook', $array['callback'] );

		// Injected reserved keys must not appear.
		$this->assertArrayNotHasKey( 'api_key', $array );
		$this->assertArrayNotHasKey( 'blog', $array );
		$this->assertArrayNotHasKey( 'is_test', $array );
		$this->assertArrayNotHasKey( 'blog_lang[]', $array );
		$this->assertArrayNotHasKey( 'blog_charset[0]', $array );
		$this->assertArrayNotHasKey( 'comment_context[]', $array );
		$this->assertArrayNotHasKey( 'comment_context[0]', $array );
		$this->assertArrayNotHasKey( 'classify[]', $array );

		// Non-reserved server variables are included.
		$this->assertSame( 'text/html', $array['HTTP_ACCEPT'] );
		$this->assertSame( '172.16.0.1', $array['REMOTE_ADDR'] );
	}

	public function testValidatesUserIp(): void {
		$this->expectException( ValidationException::class );
		$this->expectExceptionMessage( 'userIp' );

		new Content( userIp: 'not-a-valid-ip' );
	}

	public function testValidatesAuthorEmail(): void {
		$this->expectException( ValidationException::class );
		$this->expectExceptionMessage( 'authorEmail' );

		new Content(
			userIp: '192.168.1.1',
			authorEmail: 'not-a-valid-email',
		);
	}

	public function testAcceptsValidAuthorEmail(): void {
		$content = new Content(
			userIp: '192.168.1.1',
			authorEmail: 'user@example.com',
		);

		$this->assertSame( 'user@example.com', $content->authorEmail );
	}

	public function testValidatesCommentCheckResponse(): void {
		$this->expectException( ValidationException::class );
		$this->expectExceptionMessage( 'commentCheckResponse' );

		new Content(
			userIp: '192.168.1.1',
			commentCheckResponse: 'maybe',
		);
	}

	public function testAcceptsValidCommentCheckResponseStrings(): void {
		$true = new Content( userIp: '192.168.1.1', commentCheckResponse: 'true' );
		$this->assertSame( CheckResponse::Spam, $true->commentCheckResponse );

		$false = new Content( userIp: '192.168.1.1', commentCheckResponse: 'false' );
		$this->assertSame( CheckResponse::Ham, $false->commentCheckResponse );
	}

	public function testAcceptsCheckResponseEnum(): void {
		$content = new Content( userIp: '192.168.1.1', commentCheckResponse: CheckResponse::Spam );
		$this->assertSame( CheckResponse::Spam, $content->commentCheckResponse );
	}

	public function testWithFeedbackAcceptsCheckResponseEnum(): void {
		$content  = new Content( userIp: '192.168.1.1' );
		$feedback = $content->withFeedback( 'admin', CheckResponse::Ham );

		$this->assertSame( CheckResponse::Ham, $feedback->commentCheckResponse );
		$this->assertSame( 'false', $feedback->toArray()['comment_check_response'] );
	}

	public function testWithFeedbackReturnsNewInstanceWithFeedbackFields(): void {
		$original = new Content(
			userIp: '192.168.1.1',
			userAgent: 'Mozilla/5.0',
			body: 'Test comment',
			authorName: 'John Doe',
			authorEmail: 'john@example.com',
		);

		$feedback = $original->withFeedback( 'admin', 'true' );

		// Feedback fields are set.
		$this->assertSame( 'admin', $feedback->reporter );
		$this->assertSame( CheckResponse::Spam, $feedback->commentCheckResponse );

		// Original fields are preserved.
		$this->assertSame( '192.168.1.1', $feedback->userIp );
		$this->assertSame( 'Mozilla/5.0', $feedback->userAgent );
		$this->assertSame( 'Test comment', $feedback->body );
		$this->assertSame( 'John Doe', $feedback->authorName );
		$this->assertSame( 'john@example.com', $feedback->authorEmail );

		// Original is unchanged.
		$this->assertNull( $original->reporter );
		$this->assertNull( $original->commentCheckResponse );
	}

	public function testHoneypotFieldValueRequiresFieldName(): void {
		$this->expectException( ValidationException::class );
		$this->expectExceptionMessage( 'honeypotFieldValue' );

		new Content(
			userIp: '192.168.1.1',
			honeypotFieldValue: 'bot-filled',
		);
	}

	public function testRejectsReservedHoneypotFieldName(): void {
		$cases = [
			'plain reserved key' => 'user_ip',
			'bracketed indexed'  => 'comment_context[0]',
			'bracketed empty'    => 'blog_lang[]',
			'classify suffix'    => 'classify[]',
			'whitespace only'    => '   ',
			'empty string'       => '',
		];

		foreach ( $cases as $label => $fieldName ) {
			try {
				new Content(
					userIp: '192.168.1.1',
					honeypotFieldName: $fieldName,
					honeypotFieldValue: 'bot-filled',
				);
				$this->fail( sprintf( 'Expected exception for %s (%s)', $label, $fieldName ) );
			} catch ( ValidationException $e ) {
				$this->assertStringContainsString( 'honeypotFieldName', $e->getMessage(), $label );
			}
		}
	}

	public function testServerVariablesFilteredAtConstruction(): void {
		$content = new Content(
			userIp: '192.168.1.1',
			serverVariables: [
				'HTTP_ACCEPT' => 'text/html',
				'user_ip'     => 'injected',
				'api_key'     => 'stolen',
				'blog'        => 'https://evil.com',
			],
		);

		// Reserved keys are filtered at construction, not just in toArray().
		$this->assertArrayNotHasKey( 'user_ip', $content->serverVariables );
		$this->assertArrayNotHasKey( 'api_key', $content->serverVariables );
		$this->assertArrayNotHasKey( 'blog', $content->serverVariables );
		$this->assertArrayHasKey( 'HTTP_ACCEPT', $content->serverVariables );
	}

	/**
	 * Credentials and IP-override headers are dropped whichever path built
	 * the Content (fromRequest, fromArray, or the constructor).
	 */
	public function testServerVariablesDropCredentialsAndIpOverrideHeaders(): void {
		$content = new Content(
			userIp: '192.168.1.1',
			serverVariables: [
				'HTTP_COOKIE'                  => 'session=abc',
				'HTTP_AUTHORIZATION'           => 'Bearer s3cret',
				'HTTP_X_API_KEY'               => 'key',
				'HTTP_X_ACCESS_TOKEN'          => 'token',
				'HTTP_X_CSRF'                  => 'csrf',
				'HTTP_X_XSRF'                  => 'xsrf',
				'HTTP_X_SESSION_ID'            => 'sess',
				'HTTP_X_HUB_SIGNATURE'         => 'sha1=abc',
				'HTTP_X_CLIENT_SECRET'         => 'secret',
				'http_x_db_password'           => 'pw',
				'HTTP_X_BEARER'                => 'bearer',
				'HTTP_X_CREDENTIAL'            => 'cred',
				'HTTP_X_JWT_PAYLOAD'           => 'jwt',
				'HTTP_X_SAML_ASSERTION'        => 'saml',
				'HTTP_X_FORWARDED_CLIENT_CERT' => 'By=spiffe://a;Subject="CN=alice"',
				'PHP_AUTH_PW'                  => 'hunter2',
				'PHP_AUTH_DIGEST'              => 'username="alice"',
				'HTTP_X_AMZN_OIDC_DATA'        => 'oidc',
				'HTTP_X_SHOPIFY_HMAC_SHA256'   => 'hmac',
				'HTTP_X_REAL_IP'               => '203.0.113.9',
				'HTTP_TRUE_CLIENT_IP'          => '203.0.113.9',
				'HTTP_AKAMAI_ORIGIN_HOP'       => '1',
				'HTTP_X_VARNISH'               => '12345',
				'HTTP_X_CLUSTER_CLIENT_IP'     => '203.0.113.9',
				'HTTP_X_CLIENTIP'              => '203.0.113.9',
				'HTTP_CLIENT_IP'               => '203.0.113.9',
				'HTTP_SOURCE_IP'               => '203.0.113.9',
				'HTTP_X_IP_TRAIL'              => '203.0.113.9',
				'HTTP_FORWARDED'               => 'for=203.0.113.9',
				'HTTP_ACCEPT'                  => 'text/html',
				'HTTP_X_FORWARDED_FOR'         => '198.51.100.7',
				'HTTP_CF_CONNECTING_IP'        => '198.51.100.7',
				'POST_comment_post_ID'         => '42',
			],
		);

		$this->assertSame(
			[
				'HTTP_ACCEPT'           => 'text/html',
				'HTTP_X_FORWARDED_FOR'  => '198.51.100.7',
				'HTTP_CF_CONNECTING_IP' => '198.51.100.7',
				'POST_comment_post_ID'  => '42',
			],
			$content->serverVariables
		);
	}

	public function testWithFeedbackValidatesCommentCheckResponse(): void {
		$content = new Content( userIp: '192.168.1.1' );

		$this->expectException( ValidationException::class );
		$this->expectExceptionMessage( 'commentCheckResponse' );

		$content->withFeedback( 'admin', 'invalid' );
	}

	public function testToArrayIncludesCallback(): void {
		$content = new Content(
			userIp: '192.168.1.1',
			callback: 'https://example.com/webhook',
		);

		$array = $content->toArray();

		$this->assertSame( 'https://example.com/webhook', $array['callback'] );
	}

	public function testCallbackNullOmittedFromToArray(): void {
		$content = new Content( userIp: '192.168.1.1' );

		$this->assertNull( $content->callback );
		$this->assertArrayNotHasKey( 'callback', $content->toArray() );
	}

	public function testWithFeedbackStripsCallback(): void {
		$original = new Content(
			userIp: '192.168.1.1',
			callback: 'https://example.com/webhook',
			blogLang: 'en',
			blogCharset: 'UTF-8',
			contextValues: [ 'contact-form' ],
			classify: true,
		);

		$feedback = $original->withFeedback( 'admin', 'true' );

		$this->assertNull( $feedback->callback );
		$this->assertSame( 'en', $feedback->blogLang );
		$this->assertSame( 'UTF-8', $feedback->blogCharset );
		$this->assertSame( [ 'contact-form' ], $feedback->contextValues );
		$this->assertFalse( $feedback->classify );
		$this->assertArrayNotHasKey( 'classify', $feedback->toArray() );
	}

	public function testCommentCheckOnlyKeysAreAlsoReserved(): void {
		// Locks the invariant that every comment-check-only key is also a reserved
		// key, so callers cannot smuggle stripped fields back in via serverVariables.
		$reflection = new \ReflectionClass( Content::class );
		$reserved   = $reflection->getConstant( 'RESERVED_KEYS' );
		$checkOnly  = $reflection->getConstant( 'COMMENT_CHECK_ONLY_KEYS' );

		$this->assertIsArray( $reserved );
		$this->assertIsArray( $checkOnly );

		foreach ( array_keys( $checkOnly ) as $key ) {
			$this->assertArrayHasKey(
				$key,
				$reserved,
				sprintf( '"%s" is comment-check-only but missing from RESERVED_KEYS', $key )
			);
		}
	}

	public function testToFeedbackArrayStripsCommentCheckOnlyFields(): void {
		$content = new Content(
			userIp: '192.168.1.1',
			callback: 'https://example.com/webhook',
			classify: true,
			contextValues: [ 'contact-form' ],
		);

		$feedback = $content->toFeedbackArray();
		$check    = $content->toArray();

		$this->assertArrayHasKey( 'callback', $check );
		$this->assertArrayHasKey( 'classify', $check );
		$this->assertArrayNotHasKey( 'callback', $feedback );
		$this->assertArrayNotHasKey( 'classify', $feedback );
		$this->assertSame( [ 'contact-form' ], $feedback['comment_context'] );
		$this->assertSame( '192.168.1.1', $feedback['user_ip'] );
	}
}
