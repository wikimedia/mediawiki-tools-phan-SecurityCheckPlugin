<?php declare( strict_types=1 );

namespace SecurityCheckPlugin;

/**
 * Value object for a step in the caused-by lines, together with its data.
 */
class CausedByNode {
	public function __construct(
		public readonly CausedByStep $step,
		private CausedByEntry $entry
	) {
	}

	public function getEntry(): CausedByEntry {
		return $this->entry;
	}

	public function withEntry( CausedByEntry $entry ): self {
		$ret = clone $this;
		$ret->entry = $entry;
		return $ret;
	}

	public function equals( self $other ): bool {
		return $this->step === $other->step &&
			$this->entry->taintedness === $other->entry->taintedness &&
			$this->entry->links === $other->entry->links;
	}

	public function toDebugString( string $indent = '' ): string {
		return "$indent\[\n" .
			"$indent\tT: " . $this->entry->taintedness->toShortString() . "\n" .
			"$indent\tS: " . $this->step->toDebugString() . "\n" .
			"$indent\tLinks: " . ( $this->entry->links?->toString( "$indent\t" ) ?? 'none' ) . "\n" .
			"$indent]";
	}
}
