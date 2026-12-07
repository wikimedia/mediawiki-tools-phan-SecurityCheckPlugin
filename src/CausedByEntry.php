<?php declare( strict_types=1 );

namespace SecurityCheckPlugin;

/**
 * Value object for the data of a step in the caused-by lines: the taintedness that the step causes, and the links
 * that the step keeps.
 */
readonly class CausedByEntry {
	/**
	 * Note, links are nullable for performance.
	 * TODO: Should we also make the taintedness nullable for the same reason?
	 */
	public function __construct(
		public Taintedness $taintedness,
		public ?MethodLinks $links
	) {
	}

	public function asMergedWith( self $other ): self {
		if ( $other === $this ) {
			return $this;
		}

		$newTaint = $this->taintedness->asMergedWith( $other->taintedness );
		$curLinks = $this->links;
		$otherLinks = $other->links;
		if ( $otherLinks && !$curLinks ) {
			$newLinks = $otherLinks;
		} elseif ( $otherLinks && $otherLinks !== $curLinks ) {
			$newLinks = $curLinks->asMergedWith( $otherLinks );
		} else {
			$newLinks = $curLinks;
		}
		return new self( $newTaint, $newLinks );
	}

	public function isEmpty(): bool {
		return $this->taintedness->isSafe() && ( !$this->links || $this->links->isEmpty() );
	}
}
