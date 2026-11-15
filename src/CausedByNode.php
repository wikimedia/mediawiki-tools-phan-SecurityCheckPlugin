<?php declare( strict_types=1 );

namespace SecurityCheckPlugin;

use Phan\Language\Element\FunctionInterface;

/**
 * Value object for a node in the graph of caused-by lines. Each node is made up of 5 parts:
 *
 * 1 - A CausedByStep
 * 2 - Optionally, a "reverse" entry that is shown before the inputs of the node (so that these lines come in the
 *     reverse order of the flow). It has the taintedness of the step: the taintedness of the value that the
 *     step gets from its inputs, or for a sink line, the taintedness of the sink. Lines that get their value from
 *     other lines ({@see CausedByLines::withAddedLinesFrom}) and sink lines always use this entry for their
 *     taintedness, also when they have no inputs.
 *     For example, the step of `$a = $b;` has a reverse entry, so it is shown before the lines of `$b`.
 * 3 - Optionally, a "forward" entry that is shown after the inputs of the node (so that these lines come in the order
 *     of the flow). It has the links of a line, and also the taintedness of a line that is added after the current
 *     lines ({@see CausedByLines::withAddedLines}).
 *     For example, in a function with a parameter `$p`, the step of `$a = $p;` has a forward entry with links to
 *     `$p`.
 * 4 - Zero or more inputs, that is, nodes whose value flows into the step (and that come before the step in the flow).
 *     For example, in `$a = $b;`, the last step of the lines of `$b` is an input of the assignment step.
 *     In `$a = $b . $c;`, the step has two inputs. A node without inputs marks the start of the flow (like the
 *     assignment in `$a = $_GET;`, since `$_GET` has no lines). The entries tell where the inputs are shown, relative
 *     to the step.
 * 5 - Zero or more "preceding lines", which are always shown before the step but don't give taintedness to the step.
 *     The lines of an argument are preceding lines of the steps where the value of the parameter enters the function.
 *     Unlike an input, a preceding line is shown only once in the list, even when more than one node has it (for
 *     example, when the parameter enters the function at more than one step). See {@see CausedByGraphRenderer}.
 *     For example, in:
 *     ```
 *       function f( $p ) {
 *         $a = $p;
 *         return $a;
 *       }
 *       $b = $_GET['x'];
 *       echo f( $b );
 *     ```
 *     The step of `$b = $_GET['x'];` is a preceding line of the step of `$a = $p;`. So, the caused-by lines for the
 *     echo are: 5, 2, 3. If `f` also had `$c = $p;` and returned `$a . $c`, the step of `$b = $_GET['x'];` would be
 *     a preceding line of both assignments, so it would be shown only once.
 */
class CausedByNode {
	/**
	 * @param CausedByStep $step
	 * @param CausedByEntry|null $reverseEntry Shown before the inputs, in the reverse order of the flow
	 * @param CausedByEntry|null $forwardEntry Shown after the inputs, in the order of the flow
	 * @param list<int> $inputs Inputs whose position depends on the entries
	 * @param list<int> $precedingLines Nodes that are always shown before the step and don't give it any taintedness
	 */
	public function __construct(
		public readonly CausedByStep $step,
		private ?CausedByEntry $reverseEntry,
		private ?CausedByEntry $forwardEntry,
		private array $inputs = [],
		private array $precedingLines = []
	) {
	}

	public function getID(): int {
		return $this->step->getID();
	}

	public function getReverseEntry(): ?CausedByEntry {
		return $this->reverseEntry;
	}

	public function getForwardEntry(): ?CausedByEntry {
		return $this->forwardEntry;
	}

	public function hasEntries(): bool {
		return $this->reverseEntry || $this->forwardEntry;
	}

	public function hasLinks(): bool {
		return $this->reverseEntry?->links || $this->forwardEntry?->links;
	}

	/**
	 * Whether one of the entries has links to the given parameter of the given function.
	 */
	public function hasLinksForParam( FunctionInterface $func, int $param ): bool {
		return $this->reverseEntry?->links?->hasDataForFuncAndParam( $func, $param ) ||
			$this->forwardEntry?->links?->hasDataForFuncAndParam( $func, $param );
	}

	/**
	 * @return list<int>
	 */
	public function getInputs(): array {
		return $this->inputs;
	}

	/**
	 * @return list<int>
	 */
	public function getPrecedingLines(): array {
		return $this->precedingLines;
	}

	/**
	 * @return list<int>
	 */
	public function getInputsAndPrecedingLines(): array {
		return array_merge( $this->inputs, $this->precedingLines );
	}

	/**
	 * @param list<int> $ids
	 */
	public function withAddedPrecedingLines( array $ids ): self {
		$ret = clone $this;
		$ret->precedingLines = $ret->getMergedIDs( $ret->precedingLines, $ids );
		return $ret;
	}

	/**
	 * Returns a copy of $this without the inputs and preceding lines for which $keep returns false.
	 *
	 * @param callable(int):bool $keep
	 */
	public function withFilteredInputsAndPrecedingLines( callable $keep ): self {
		$ret = clone $this;
		$ret->inputs = array_values( array_filter( $this->inputs, $keep ) );
		$ret->precedingLines = array_values( array_filter( $this->precedingLines, $keep ) );
		return $ret;
	}

	/**
	 * Merge the entries, the inputs and the preceding lines of a node for the same step.
	 *
	 * @param self $other
	 * @param int $dimDepth Only used for assignments; depth of the array index access on the LHS.
	 */
	public function asMergedWith( self $other, int $dimDepth = 0 ): self {
		if ( $other === $this ) {
			return $this;
		}
		$ret = clone $this;
		if ( $other->reverseEntry ) {
			$ret->reverseEntry = $this->reverseEntry
				? $this->reverseEntry->asMergedWith( $other->reverseEntry, $dimDepth )
				: $other->reverseEntry;
		}
		if ( $other->forwardEntry ) {
			$ret->forwardEntry = $this->forwardEntry
				? $this->forwardEntry->asMergedWith( $other->forwardEntry, $dimDepth )
				: $other->forwardEntry;
		}
		// An ID that $this already has keeps its list and its position.
		$ret->precedingLines = $ret->getMergedIDs( $ret->precedingLines, $other->precedingLines );
		$ret->inputs = $ret->getMergedIDs( $ret->inputs, $other->inputs );
		return $ret;
	}

	/**
	 * Returns a copy of $this, where $mapper changes each entry. If $mapper returns null, the entry is removed.
	 *
	 * @param callable(Taintedness,MethodLinks|null):(CausedByEntry|null) $mapper
	 */
	public function withMappedEntries( callable $mapper ): self {
		$ret = clone $this;
		$ret->reverseEntry = $this->reverseEntry ? self::mapEntry( $this->reverseEntry, $mapper ) : null;
		$ret->forwardEntry = $this->forwardEntry ? self::mapEntry( $this->forwardEntry, $mapper ) : null;
		return $ret;
	}

	/**
	 * @param CausedByEntry $entry
	 * @param callable(Taintedness,MethodLinks|null):(CausedByEntry|null) $mapper
	 * @return CausedByEntry|null Null if $mapper returns null or an empty entry
	 */
	private static function mapEntry( CausedByEntry $entry, callable $mapper ): ?CausedByEntry {
		$new = $mapper( $entry->taintedness, $entry->links );
		return $new && !$new->isEmpty() ? $new : null;
	}

	/**
	 * Merge one list of IDs of this node (the inputs or the preceding lines) with the same list of another node for
	 * the same step.
	 *
	 * An ID that is already in one of the two lists of this node keeps its list and its position. So, an ID is
	 * never in both lists. Also, the ID of this node is never added, so that a node isn't its own input.
	 *
	 * @param list<int> $ids A list of this node (inputs or preceding lines)
	 * @param list<int> $otherIDs The same list of the other node
	 * @return list<int> $ids, followed by the IDs in $otherIDs that are not already inputs or preceding lines of this
	 *   node, and that are not the ID of this node
	 */
	private function getMergedIDs( array $ids, array $otherIDs ): array {
		$ownID = $this->getID();
		$existingIDs = $this->getInputsAndPrecedingLines();
		foreach ( $otherIDs as $id ) {
			if ( $id !== $ownID && !in_array( $id, $ids, true ) && !in_array( $id, $existingIDs, true ) ) {
				$ids[] = $id;
			}
		}
		return $ids;
	}

	/**
	 * @param bool $isRoot
	 * @param array<int,CausedByNode> $connectedNodes
	 * @param string $indent
	 */
	public function toDebugString( bool $isRoot, array $connectedNodes, string $indent = '' ): string {
		$entryStrings = [];
		foreach ( [ 'Reverse' => $this->reverseEntry, 'Forward' => $this->forwardEntry ] as $name => $entry ) {
			if ( $entry ) {
				$entryStrings[] = "$indent\t$name: " .
					"T: " . $entry->taintedness->toShortString() . ', ' .
					"Links: " . ( $entry->links?->toString( "$indent\t\t" ) ?? 'none' );
			}
		}

		$getStepString = static fn ( int $i ): string => $connectedNodes[$i]->step->toDebugString();
		return "$indent\[\n" .
			"$indent\tS: " . $this->step->toDebugString() . ( $isRoot ? ' (root)' : '' ) . "\n" .
			implode( "\n", $entryStrings ) . "\n" .
			"$indent\tInputs: " . implode( ', ', array_map( $getStepString, $this->inputs ) ) . "\n" .
			"$indent\tPreceding: " . implode( ', ', array_map( $getStepString, $this->precedingLines ) ) . "\n" .
			"$indent]";
	}
}
