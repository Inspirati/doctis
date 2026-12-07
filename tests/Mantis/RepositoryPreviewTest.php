<?php
namespace Mantis\tests\Mantis;

require_api( 'repository_preview_api.php' );

/** Real Git objects, with no database or operational repository writes. */
class RepositoryPreviewTest extends MantisCoreBase {
	private string $root;
	private array $repo;
	private string $first;
	private string $second;

	protected function setUp(): void {
		parent::setUp();
		$this->root = sys_get_temp_dir() . '/doctis-preview-' . bin2hex( random_bytes( 8 ) );
		mkdir( $this->root, 0700 );
		$this->repo = array( 'bare' => $this->root . '/.git' );
		$this->git( 'init -q -b main' );
		$this->git( 'config user.name Preview' );
		$this->git( 'config user.email preview@example.test' );
		mkdir( $this->root . '/sub folder' );
		file_put_contents( $this->root . '/README.md', "# Original\n\nRecorded content." );
		file_put_contents( $this->root . '/readme.md', 'Lowercase fallback' );
		file_put_contents( $this->root . '/sub folder/README.md', '# Subtree' );
		$this->git( 'add .' );
		$this->git( 'commit -q -m original' );
		$this->first = $this->git( 'rev-parse HEAD' );
		file_put_contents( $this->root . '/README.md', '# Newer content' );
		$this->git( 'add .' );
		$this->git( 'commit -q -m newer' );
		$this->second = $this->git( 'rev-parse HEAD' );
	}

	protected function tearDown(): void {
		$t_iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $this->root, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST );
		foreach( $t_iterator as $t_file ) {
			$t_file->isDir() && !$t_file->isLink() ? rmdir( $t_file->getPathname() ) : unlink( $t_file->getPathname() );
		}
		rmdir( $this->root );
		parent::tearDown();
	}

	private function git( string $p_args ): string {
		$t_output = git_store_run( $this->root, false, $p_args, $t_rc );
		$this->assertSame( 0, $t_rc, $p_args );
		return trim( $t_output );
	}

	private function commit(): string {
		$this->git( 'add -A' );
		$this->git( 'commit -q -m fixture' );
		return $this->git( 'rev-parse HEAD' );
	}

	public function testRecordedCommitAndSubtreeDoNotFollowHead(): void {
		$t_old = repository_preview_readme( $this->repo, $this->first );
		$this->assertSame( 'ok', $t_old['status'] );
		$this->assertSame( "# Original\n\nRecorded content.", $t_old['content'] );
		$this->assertSame( '# Newer content', repository_preview_readme( $this->repo, $this->second )['content'] );
		$t_sub = repository_preview_readme( $this->repo, $this->first, 'sub folder' );
		$this->assertSame( 'sub folder/README.md', $t_sub['path'] );
		$this->assertSame( '# Subtree', $t_sub['content'] );
	}

	public function testCaseFallbackAndMissingReadme(): void {
		unlink( $this->root . '/README.md' );
		$t_sha = $this->commit();
		$this->assertSame( 'Lowercase fallback', repository_preview_readme( $this->repo, $t_sha )['content'] );
		unlink( $this->root . '/readme.md' );
		$t_sha = $this->commit();
		$this->assertSame( 'missing', repository_preview_readme( $this->repo, $t_sha )['status'] );
		$this->assertSame( 'unavailable', repository_preview_readme( $this->repo, 'HEAD' )['status'] );
		$this->assertSame( 'unavailable', repository_preview_readme( $this->repo, str_repeat( '0', 40 ) )['status'] );
		$this->assertSame( 'unavailable', repository_preview_readme( $this->repo, $t_sha, '../outside' )['status'] );
	}

	public function testSymlinksBinaryOversizeAndLfsAreNotRendered(): void {
		unlink( $this->root . '/README.md' );
		symlink( '/etc/passwd', $this->root . '/README.md' );
		$this->assertSame( 'unavailable', repository_preview_readme( $this->repo, $this->commit() )['status'] );
		unlink( $this->root . '/README.md' );
		file_put_contents( $this->root . '/README.md', "binary\0payload" );
		$this->assertSame( 'binary', repository_preview_readme( $this->repo, $this->commit() )['status'] );
		file_put_contents( $this->root . '/README.md', "invalid\xff" );
		$this->assertSame( 'binary', repository_preview_readme( $this->repo, $this->commit() )['status'] );
		file_put_contents( $this->root . '/README.md', str_repeat( 'x', 262145 ) );
		$this->assertSame( 'too_large', repository_preview_readme( $this->repo, $this->commit() )['status'] );
		file_put_contents( $this->root . '/README.md', "version https://git-lfs.github.com/spec/v1\noid sha256:"
			. str_repeat( 'a', 64 ) . "\nsize 123\n" );
		$this->assertSame( 'unavailable', repository_preview_readme( $this->repo, $this->commit() )['status'] );
	}

	public function testMarkdownFormattingAndHeadingLinks(): void {
		$t_html = repository_preview_markdown( "# Build **guide**\n\n[Jump](#build-guide)\n\n"
			. "# Build **guide**\n\n# Build guide-1\n\n```php\n<script>literal</script>\n```\n\n"
			. "| Item | Value |\n| --- | --- |\n| One | Two |\n", 1, $this->first, '', false );
		$this->assertStringContainsString( '<h1 id="repository-readme-build-guide">Build <strong>guide</strong></h1>', $t_html );
		$this->assertStringContainsString( 'href="#repository-readme-build-guide"', $t_html );
		$this->assertStringContainsString( 'id="repository-readme-build-guide-1"', $t_html );
		$this->assertStringContainsString( 'id="repository-readme-build-guide-1-1"', $t_html );
		$this->assertStringContainsString( '<table>', $t_html );
		$this->assertStringContainsString( '&lt;script&gt;literal&lt;/script&gt;', $t_html );
	}

	public function testUnsafeHtmlLinksAndImagesCannotExecuteOrLoad(): void {
		$t_html = repository_preview_markdown( '<script>alert(1)</script>' . "\n\n"
			. '[bad](javascript:alert%281%29) [encoded](jav&#x61;script:alert%281%29) '
			. '[data](data:text/html,payload) [protocol](//example.test/pixel) '
			. '![Diagram](https://example.test/pixel.png)' . "\n\n"
			. '[Good](https://example.test/guide) [Mail](mailto:user@example.test)',
			1, $this->first, '', true );
		$this->assertStringNotContainsString( '<script', $t_html );
		$this->assertStringNotContainsString( '<img', $t_html );
		$this->assertStringNotContainsString( 'href="javascript:', $t_html );
		$this->assertStringNotContainsString( 'href="data:', $t_html );
		$this->assertStringNotContainsString( 'href="//', $t_html );
		$this->assertStringContainsString( '[Diagram]', $t_html );
		$this->assertStringContainsString( 'href="https://example.test/guide"', $t_html );
		$this->assertStringContainsString( 'href="mailto:user@example.test"', $t_html );
	}

	public function testRelativeLinksKeepCommitAndRespectBrowseAccessAndSubtree(): void {
		$t_url = repository_preview_link( './docs/guide%20one.md', 23, $this->first, 'sub folder', true );
		parse_str( parse_url( $t_url, PHP_URL_QUERY ), $t_query );
		$this->assertSame( 'dwg_repo_file_download.php', parse_url( $t_url, PHP_URL_PATH ) );
		$this->assertSame( array( 'project_id' => '23', 'rev' => $this->first,
			'path' => 'sub folder/docs/guide one.md' ), $t_query );
		$this->assertNull( repository_preview_link( 'docs/a.md', 23, $this->first, '', false ) );
		foreach( array( '../private.md', '%2e%2e/private.md', '/outside.md', 'file:///etc/passwd',
			'javascript:alert(1)', "docs/%00file", 'docs/%5cfile' ) as $t_bad ) {
			$this->assertNull( repository_preview_link( $t_bad, 23, $this->first, 'sub folder', true ), $t_bad );
		}
		$this->assertStringStartsWith( 'dwg_repo_files_page.php?',
			repository_preview_link( 'docs/', 23, $this->first, '', true ) );
		$t_html = repository_preview_markdown( '[Restricted](private.md)', 23, $this->first, '', false );
		$this->assertSame( '<p><span>Restricted</span></p>', $t_html );
	}
}
