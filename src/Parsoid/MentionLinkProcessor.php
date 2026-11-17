<?php

namespace AtMentions\Parsoid;

use AtMentions\Mention;
use AtMentions\MentionStore;
use MediaWiki\Title\TitleFactory;
use MediaWiki\User\UserFactory;
use Wikimedia\Parsoid\DOM\DocumentFragment;
use Wikimedia\Parsoid\DOM\Element;
use Wikimedia\Parsoid\DOM\Node;
use Wikimedia\Parsoid\Ext\DOMProcessor;
use Wikimedia\Parsoid\Ext\ParsoidExtensionAPI;

/**
 * Parsoid counterpart of `ProcessMentions::onHtmlPageLinkRendererEnd`, which Parsoid does not invoke
 * for links within the content.
 *
 * Unlike the legacy hook handler it does NOT replace the link text with the user's real name:
 * Parsoid HTML is also used for editing (VisualEditor), so the text would end up in the wikitext.
 * It also does not set the "at-mention" class, as Parsoid's `AddRedLinks` pass, which runs after
 * extension DOM processors, resets the `class` attribute of all wikilinks.
 */
class MentionLinkProcessor extends DOMProcessor {

	public const STYLE =
		'background-color: #e5e4ff; ' .
		'border: 1px solid #acaeff; ' .
		'padding: 0 2px; ' .
		'border-radius: 2px;';

	/**
	 * @param MentionStore $store
	 * @param TitleFactory $titleFactory
	 * @param UserFactory $userFactory
	 */
	public function __construct(
		private readonly MentionStore $store,
		private readonly TitleFactory $titleFactory,
		private readonly UserFactory $userFactory
	) {
	}

	/**
	 * @inheritDoc
	 */
	public function wtPostprocess(
		ParsoidExtensionAPI $extApi, DocumentFragment|Element $root, array $options
	): void {
		$pageConfig = $extApi->getPageConfig();
		if ( !$pageConfig->getRevisionId() || $pageConfig->getContentModel() !== CONTENT_MODEL_WIKITEXT ) {
			return;
		}

		$linkPrefix = $extApi->getSiteConfig()->relativeLinkPrefix();
		$userLinks = [];
		foreach ( $this->getElements( $root, 'a' ) as $anchor ) {
			if ( !in_array( 'mw:WikiLink', $this->getTokens( $anchor, 'rel' ), true ) ) {
				continue;
			}
			$username = $this->getUsername( $anchor->getAttribute( 'href' ) ?? '', $linkPrefix );
			if ( $username !== null ) {
				$userLinks[] = [ $anchor, $username ];
			}
		}
		// Checked only after finding user links, to avoid database access for most parses
		if ( !$userLinks ) {
			return;
		}
		$pageLinkTarget = $pageConfig->getLinkTarget();
		$pageTitle = $this->titleFactory->makeTitle(
			$pageLinkTarget->getNamespace(),
			$pageLinkTarget->getDBkey()
		);
		if (
			$pageTitle->getNamespace() === NS_MEDIAWIKI ||
			!$pageTitle->exists() ||
			!$pageTitle->isContentPage()
		) {
			return;
		}

		$mentioned = array_map(
			static fn ( Mention $mention ) => $mention->getUser()->getName(),
			$this->store->forPage( $pageTitle )->query()
		);
		foreach ( $userLinks as [ $anchor, $username ] ) {
			if ( !in_array( $username, $mentioned, true ) ) {
				continue;
			}
			$anchor->setAttribute( 'style', self::STYLE );
		}
	}

	/**
	 * Remove the decoration again before Parsoid serializes (VisualEditor) HTML to wikitext
	 *
	 * @inheritDoc
	 */
	public function htmlPreprocess( ParsoidExtensionAPI $extApi, Element $root ): void {
		foreach ( $this->getElements( $root, 'a' ) as $anchor ) {
			if ( $anchor->getAttribute( 'style' ) === self::STYLE ) {
				$anchor->removeAttribute( 'style' );
			}
		}
	}

	/**
	 * Parsoid uses URLs relative to the article path, e.g. `./User:Foo?action=edit&redlink=1`
	 *
	 * @param string $href
	 * @param string $linkPrefix
	 * @return string|null
	 */
	private function getUsername( string $href, string $linkPrefix ): ?string {
		if ( $href === '' || $linkPrefix === '' || !str_starts_with( $href, $linkPrefix ) ) {
			return null;
		}
		$text = rawurldecode( preg_replace( '/[?#].*$/s', '', substr( $href, strlen( $linkPrefix ) ) ) );
		$title = $text !== '' ? $this->titleFactory->newFromText( $text ) : null;
		if ( !$title || $title->getNamespace() !== NS_USER || $title->isSubpage() ) {
			return null;
		}
		$user = $this->userFactory->newFromName( $title->getText() );
		return $user ? $user->getName() : null;
	}

	/**
	 * @param Node $root
	 * @param string $tagName
	 * @return Element[]
	 */
	private function getElements( Node $root, string $tagName ): array {
		$elements = [];
		$stack = [ $root ];
		while ( $stack ) {
			$node = array_pop( $stack );
			if ( $node instanceof Element && strtolower( $node->nodeName ) === $tagName ) {
				$elements[] = $node;
			}
			for ( $child = $node->lastChild; $child !== null; $child = $child->previousSibling ) {
				$stack[] = $child;
			}
		}
		return $elements;
	}

	/**
	 * @param Element $element
	 * @param string $attribute
	 * @return string[]
	 */
	private function getTokens( Element $element, string $attribute ): array {
		return preg_split(
			'/\s+/', trim( $element->getAttribute( $attribute ) ?? '' ), -1, PREG_SPLIT_NO_EMPTY
		);
	}
}
