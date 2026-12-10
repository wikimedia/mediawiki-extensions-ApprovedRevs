<?php

use MediaWiki\FileRepo\File\File;
use MediaWiki\Html\Html;
use MediaWiki\Linker\Linker;
use MediaWiki\MainConfigNames;
use MediaWiki\MediaWikiServices;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\Title\Title;
use Wikimedia\Parsoid\DOM\Element;
use Wikimedia\Parsoid\Utils\ContentUtils;
use Wikimedia\Parsoid\Utils\DOMCompat;
use Wikimedia\Parsoid\Utils\DOMUtils;

/**
 * Shows the approved version of files embedded in pages parsed with Parsoid,
 * which does not run the BeforeParserFetchFileAndTitle hook that is used for
 * this with the legacy parser.
 *
 * Parsoid picks the file version while parsing, and there is no hook for
 * changing it, so this replaces the newest version with the approved one in
 * the output. The image options from the wikitext are not in the output, so
 * the size of the approved version is worked out from the size shown for the
 * newest one, which can differ from what the legacy parser shows: an image
 * with only a height given, for example, keeps the width of the newest version.
 *
 * The version to show comes from ApprovedRevs::getFileFetchOptions(), as for
 * the legacy parser. If MediaWiki gains a hook for choosing the file version
 * in Parsoid that takes the same options, its handler can call that function,
 * and this class and its ParserOutputPostCacheTransform handler can go.
 */
class ARParsoidFileDisplayer {

	/**
	 * @param string $html Parsoid HTML, before relative links are expanded
	 * @return string The HTML, unchanged if no embedded file has an older
	 *  approved version or is blanked for having none
	 */
	public static function showApprovedFiles( string $html ): string {
		$fragment = DOMUtils::parseHTMLToFragment( DOMCompat::newDocument( true ), $html );
		$changed = false;
		$selector = 'img[resource], a[rel~="mw:MediaLink"][resource]';
		foreach ( DOMCompat::querySelectorAll( $fragment, $selector ) as $element ) {
			$title = self::getResourceTitle( $element->getAttribute( 'resource' ) );
			if ( $title === null ) {
				continue;
			}
			[ $fileTitle, $fetchOptions ] = ApprovedRevs::getFileFetchOptions( $title );
			if ( $fetchOptions['broken'] ?? false ) {
				self::showAsMissing( $element, $fileTitle );
				$changed = true;
				continue;
			}
			if ( !isset( $fetchOptions['time'] ) ) {
				continue;
			}
			$approvedTimestamp = $fetchOptions['time'];
			$repoGroup = MediaWikiServices::getInstance()->getRepoGroup();
			$newest = $repoGroup->findFile( $fileTitle );
			if ( !$newest || $newest->getTimestamp() === $approvedTimestamp ) {
				continue;
			}
			$approved = $repoGroup->findFile( $fileTitle, [ 'time' => $approvedTimestamp ] );
			if ( !$approved ) {
				continue;
			}
			if ( strtolower( $element->nodeName ) === 'img' ) {
				$changed = self::showApprovedImage( $element, $approved, $fileTitle, $approvedTimestamp ) || $changed;
			} else {
				$element->setAttribute( 'href', $approved->getUrl() );
				$changed = true;
			}
		}
		return $changed ? ContentUtils::toXML( $fragment, [ 'innerXML' => true ] ) : $html;
	}

	/**
	 * @param string|null $resource A Parsoid resource, such as ./File:Name.png
	 * @return Title|null
	 */
	private static function getResourceTitle( ?string $resource ): ?Title {
		if ( $resource === null || !str_starts_with( $resource, './' ) ) {
			return null;
		}
		$title = Title::newFromText( rawurldecode( substr( $resource, 2 ) ) );
		return $title && ( $title->inNamespace( NS_FILE ) || $title->inNamespace( NS_MEDIA ) ) ? $title : null;
	}

	/**
	 * @param Element $img
	 * @param File $approved
	 * @param Title $fileTitle
	 * @param string $approvedTimestamp
	 * @return bool Whether the image was changed
	 */
	private static function showApprovedImage(
		Element $img, File $approved, Title $fileTitle, string $approvedTimestamp
	): bool {
		$width = self::getApprovedWidth( $img, $approved );
		$params = [ 'width' => $width ];
		$box = self::getGalleryBox( $img );
		if ( $box !== null ) {
			$params = [ 'width' => $box[0], 'height' => $box[1] ];
		}
		$thumb = $approved->transform( $params );
		if ( !$thumb || $thumb->isError() ) {
			return false;
		}
		Linker::processResponsiveImages( $approved, $thumb, $params );
		$img->setAttribute( 'src', $thumb->getUrl() );
		$img->setAttribute( 'width', (string)$thumb->getWidth() );
		$img->setAttribute( 'height', (string)$thumb->getHeight() );
		if ( $thumb->responsiveUrls ) {
			$img->setAttribute( 'srcset', Html::srcSet( $thumb->responsiveUrls ) );
		} else {
			$img->removeAttribute( 'srcset' );
		}
		$img->setAttribute( 'data-file-width', (string)$approved->getWidth() );
		$img->setAttribute( 'data-file-height', (string)$approved->getHeight() );

		$link = $img->parentNode;
		if ( $link instanceof Element && strtolower( $link->nodeName ) === 'a' &&
			DOMCompat::getClassList( $link )->contains( 'mw-file-description' )
		) {
			// Link to the approved version, as the legacy parser does
			$link->setAttribute( 'href', $fileTitle->getLocalURL( [ 'filetimestamp' => $approvedTimestamp ] ) );
		}
		return true;
	}

	/**
	 * Work out the width (in pixels) to show the approved version at.
	 *
	 * @param Element $img
	 * @param File $approved
	 * @return int
	 */
	private static function getApprovedWidth( Element $img, File $approved ): int {
		$shownWidth = (int)$img->getAttribute( 'width' );
		$newestWidth = (int)$img->getAttribute( 'data-file-width' );
		$wrapper = $img->parentNode ? $img->parentNode->parentNode : null;
		$typeOf = $wrapper instanceof Element ? $wrapper->getAttribute( 'typeof' ) : '';
		$defaultSize = $wrapper instanceof Element &&
			DOMCompat::getClassList( $wrapper )->contains( 'mw-default-size' );
		$isThumb = str_contains( $typeOf, 'mw:File/Thumb' ) || str_contains( $typeOf, 'mw:File/Frameless' );

		if ( str_contains( $typeOf, 'mw:File/Frame' ) && !str_contains( $typeOf, 'mw:File/Frameless' ) ) {
			// Framed images are always shown at their own size
			return $approved->getWidth();
		}
		if ( $defaultSize && !$isThumb ) {
			return $approved->getWidth();
		}
		if ( $defaultSize ) {
			if ( $shownWidth >= $newestWidth ) {
				// The newest version was narrower than the default thumbnail width
				$services = MediaWikiServices::getInstance();
				$thumbSize = $services->getUserOptionsLookup()->getDefaultOption( 'thumbsize' );
				$shownWidth = $services->getMainConfig()->get( MainConfigNames::ThumbLimits )[$thumbSize];
			}
		}
		if ( !$approved->isVectorized() && !$approved->mustRender() ) {
			return min( $shownWidth, $approved->getWidth() );
		}
		return $shownWidth;
	}

	/**
	 * @param Element $img
	 * @return int[]|null The width and height that images in the gallery the
	 *  image is in are fitted into, or null if it is not in a gallery
	 */
	private static function getGalleryBox( Element $img ): ?array {
		$gallery = $img->parentNode;
		while ( $gallery !== null && !( $gallery instanceof Element &&
			DOMUtils::hasTypeOf( $gallery, 'mw:Extension/gallery' ) )
		) {
			$gallery = $gallery->parentNode;
		}
		if ( !$gallery instanceof Element ) {
			return null;
		}
		$options = MediaWikiServices::getInstance()->getMainConfig()->get( MainConfigNames::GalleryOptions );
		$dataMw = json_decode( $gallery->getAttribute( 'data-mw' ), true );
		$attrs = $dataMw['attrs'] ?? [];
		$width = (int)( $attrs['widths'] ?? 0 ) ?: $options['imageWidth'];
		$height = (int)( $attrs['heights'] ?? 0 ) ?: $options['imageHeight'];
		return [ $width, $height ];
	}

	/**
	 * Show a file that has no approved version as missing, as the legacy
	 * parser does when $egApprovedRevsBlankFileIfUnapproved is set.
	 *
	 * @param Element $element
	 * @param Title $title
	 */
	private static function showAsMissing( Element $element, Title $title ): void {
		$uploadUrl = SpecialPage::getTitleFor( 'Upload' )->getLocalURL( [ 'wpDestFile' => $title->getText() ] );
		$doc = $element->ownerDocument;
		if ( strtolower( $element->nodeName ) === 'a' ) {
			$element->setAttribute( 'href', $uploadUrl );
			DOMCompat::getClassList( $element )->add( 'new' );
			return;
		}
		$missing = $doc->createElement( 'span' );
		$missing->setAttribute( 'class', 'mw-file-element mw-broken-media' );
		$missing->setAttribute( 'resource', $element->getAttribute( 'resource' ) );
		$missing->appendChild( $doc->createTextNode( $title->getPrefixedText() ) );
		$link = $element->parentNode;
		if ( $link instanceof Element && strtolower( $link->nodeName ) === 'a' ) {
			$link->setAttribute( 'href', $uploadUrl );
			$link->setAttribute( 'class', 'new' );
			$link->setAttribute( 'title', $title->getPrefixedText() );
			$link->replaceChild( $missing, $element );
		} else {
			$element->parentNode->replaceChild( $missing, $element );
		}
	}
}
