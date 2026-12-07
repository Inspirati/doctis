<?php
# Read-only repository previews use the installed Markdown parser without the
# issue links, mentions and other transformations used for application text.

class RepositoryMarkdown extends Parsedown {
	private $link_url;
	private string $anchor_prefix;
	private array $headings = array();

	public function __construct( callable $p_link_url, string $p_anchor_prefix ) {
		$this->link_url = $p_link_url;
		$this->anchor_prefix = $p_anchor_prefix;
		$this->setSafeMode( true );
	}

	protected function element( array $Element ) {
		if( $Element['name'] === 'img' ) {
			# Image delivery needs its own authenticated, MIME-aware route. For
			# now retain the alternative text without fetching external images.
			$Element = array( 'name' => 'span', 'text' => '[' . $Element['attributes']['alt'] . ']' );
		} elseif( $Element['name'] === 'a' ) {
			$t_url = ( $this->link_url )( $Element['attributes']['href'] );
			if( $t_url === null ) {
				$Element['name'] = 'span';
				unset( $Element['attributes'] );
			} else {
				$Element['attributes']['href'] = $t_url;
				$Element['attributes']['rel'] = 'nofollow noopener noreferrer';
			}
		} elseif( preg_match( '/\Ah[1-6]\z/', $Element['name'] ) ) {
			# Give Markdown heading links a target within this panel, without
			# colliding with document-view anchors such as #bugnotes.
			$t_text = html_entity_decode( strip_tags( $this->line( $Element['text'] ) ), ENT_QUOTES, 'UTF-8' );
			$t_slug = mb_strtolower( $t_text, 'UTF-8' );
			$t_slug = preg_replace( '/[^\p{L}\p{M}\p{N}\s_-]/u', '', $t_slug );
			$t_slug = preg_replace( '/\s/u', '-', $t_slug );
			$t_id = $t_slug;
			$t_count = 0;
			while( isset( $this->headings[$t_id] ) ) {
				$t_id = $t_slug . '-' . ++$t_count;
			}
			$this->headings[$t_id] = true;
			$Element['attributes']['id'] = $this->anchor_prefix . $t_id;
		}
		return parent::element( $Element );
	}
}
