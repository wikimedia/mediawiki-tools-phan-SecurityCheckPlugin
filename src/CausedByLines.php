<?php declare( strict_types=1 );

namespace SecurityCheckPlugin;

use ast\Node;
use Phan\Language\Element\FunctionInterface;

/**
 * Value object used to store caused-by lines.
 */
class CausedByLines {
	// Enforce a hard limit to handle complex graphs and accidental blowups
	private const LINES_HARD_LIMIT = 500;

	/**
	 * @var list<CausedByNode>
	 */
	private array $nodes = [];

	public static function emptySingleton(): self {
		static $singleton;
		if ( !$singleton ) {
			$singleton = new self();
		}
		return $singleton;
	}

	/**
	 * Adds the given lines to this object. For assignment statements, use {@see self::withAddedAssignmentLines}
	 * @param CausedByStep[] $lines
	 * @param Taintedness $taintedness
	 * @param MethodLinks|null $links
	 */
	public function withAddedLines( array $lines, Taintedness $taintedness, ?MethodLinks $links = null ): self {
		if ( $links && $links->isEmpty() ) {
			$links = null;
		}
		if ( !$links && $taintedness->isSafe() ) {
			return $this;
		}

		$ret = new self();
		$entry = new CausedByEntry( $taintedness, $links );

		if ( !$this->nodes ) {
			foreach ( $lines as $line ) {
				$ret->nodes[] = new CausedByNode( $line, $entry );
			}
			return $ret;
		}

		$ret->nodes = $this->nodes;
		$retSteps = self::getSteps( $ret->nodes );

		foreach ( $lines as $line ) {
			if ( count( $ret->nodes ) >= self::LINES_HARD_LIMIT ) {
				break;
			}
			$idx = array_search( $line, $retSteps, true );
			if ( $idx !== false ) {
				$node = $ret->nodes[$idx];
				$ret->nodes[$idx] = $node->withEntry( $node->getEntry()->asMergedWith( $entry ) );
			} else {
				$ret->nodes[] = new CausedByNode( $line, $entry );
				$retSteps[] = $line;
			}
		}

		return $ret;
	}

	/**
	 * Merge caused-by lines from the RHS, and add the given additional lines to this object, as part of an assignment
	 * statement.
	 *
	 * @param CausedByLines $rightLines For the RHS expression
	 * @param CausedByStep[] $lines
	 * @param Taintedness $taintedness
	 * @param MethodLinks|null $links
	 */
	public function asMergedForAssignment(
		self $rightLines,
		array $lines,
		Taintedness $taintedness,
		?MethodLinks $links = null
	): self {
		if ( $links && $links->isEmpty() ) {
			$links = null;
		}
		if ( !$links && $taintedness->isSafe() ) {
			return $this->asMergedWith( $rightLines );
		}

		if ( !$rightLines->nodes ) {
			return $this->withAddedLines( $lines, $taintedness, $links );
		}

		$ret = $this->withAddedLines( $lines, $taintedness )
			->asMergedWith( $rightLines );

		if ( $links ) {
			$ret = clone $ret;
			foreach ( $lines as $line ) {
				if ( count( $ret->nodes ) >= self::LINES_HARD_LIMIT ) {
					break;
				}

				$remainingLinks = $links;
				foreach ( $ret->nodes as $node ) {
					if ( $node->step === $line ) {
						$lineLinks = $node->getEntry()->links;
						if ( $lineLinks ) {
							$remainingLinks = $remainingLinks->withoutShape( $lineLinks );
						}
					}
				}
				if ( !$remainingLinks->isEmpty() ) {
					$ret->nodes[] = new CausedByNode(
						$line,
						new CausedByEntry( Taintedness::safeSingleton(), $remainingLinks )
					);
				}
			}
		}

		return $ret;
	}

	/**
	 * If this object represents the caused-by lines for a given function parameter, apply the effect of a method call
	 * where the argument for that parameter has the specified taintedness and links.
	 */
	public function asPreservedForParameter(
		Taintedness $argTaint,
		MethodLinks $argLinks,
		FunctionInterface $func,
		int $param
	): self {
		if ( !$this->nodes ) {
			return $this;
		}
		$ret = new self;
		$argHasLinks = !$argLinks->isEmpty();
		foreach ( $this->nodes as $node ) {
			$eTaint = $node->getEntry()->taintedness;
			$eLinks = $node->getEntry()->links;
			if ( $eLinks ) {
				$preservedTaint = $eLinks->asPreservedTaintednessForFuncParam( $func, $param )
					->asTaintednessForArgument( $argTaint );
				$newTaint = $eTaint->asMergedWith( $preservedTaint );
				if ( $argHasLinks || !$newTaint->isSafe() ) {
					$ret->nodes[] = new CausedByNode( $node->step, new CausedByEntry( $newTaint, $argLinks ) );
				}
			} else {
				$ret->nodes[] = new CausedByNode( $node->step, new CausedByEntry( $eTaint, $argLinks ) );
			}
		}
		return $ret;
	}

	/**
	 * If this object represents the caused-by lines for a given function argument, apply the effect of a method call
	 * that preserves the given taintedness.
	 */
	public function asPreservedForArgument(
		PreservedTaintedness $preservedTaint
	): self {
		if ( !$this->nodes ) {
			return $this;
		}
		$ret = new self;
		foreach ( $this->nodes as $node ) {
			$newTaint = $preservedTaint->asTaintednessForArgument( $node->getEntry()->taintedness );
			// TODO: Pass appropriate links through, see I1bd8ae302e91a2b6b951953bc321ea6ae89d5955
			$newLinks = null;
			if ( !$newTaint->isSafe() ) {
				$ret->nodes[] = new CausedByNode( $node->step, new CausedByEntry( $newTaint, $newLinks ) );
			}
		}
		return $ret;
	}

	/**
	 * @param Taintedness $taintedness
	 * @todo Migrate callers to asPreservedForArgument and drop this.
	 */
	public function asIntersectedWithTaintedness( Taintedness $taintedness ): self {
		if ( !$this->nodes ) {
			return $this;
		}
		$ret = new self;
		$curTaint = $taintedness->get();
		foreach ( $this->nodes as $node ) {
			$newTaint = $curTaint !== SecurityCheckPlugin::NO_TAINT
				? $node->getEntry()->taintedness->withOnly( $curTaint )
				: Taintedness::safeSingleton();
			$ret->nodes[] = new CausedByNode( $node->step, new CausedByEntry( $newTaint, $node->getEntry()->links ) );
		}
		return $ret;
	}

	public function asFilteredForFuncAndParam( FunctionInterface $func, int $param ): self {
		if ( !$this->nodes ) {
			return $this;
		}
		$ret = new self;
		$safeTaint = Taintedness::safeSingleton();
		foreach ( $this->nodes as $node ) {
			$lineLinks = $node->getEntry()->links;
			if ( $lineLinks && $lineLinks->hasDataForFuncAndParam( $func, $param ) ) {
				$ret->nodes[] = new CausedByNode( $node->step, new CausedByEntry( $safeTaint, $lineLinks ) );
			}
		}
		return $ret;
	}

	public function getLinesForGenericReturn(): self {
		if ( !$this->nodes ) {
			return $this;
		}
		$ret = new self;
		foreach ( $this->nodes as $node ) {
			$lineTaint = $node->getEntry()->taintedness;
			if ( !$lineTaint->isSafe() ) {
				// For generic lines, links don't matter
				$ret->nodes[] = new CausedByNode( $node->step, new CausedByEntry( $lineTaint, null ) );
			}
		}
		return $ret;
	}

	/**
	 * For every line in this object, check if the line has links for $func, and if so, add preserved taintedness from
	 * $taintedness to the line.
	 *
	 * @param Taintedness $taintedness
	 * @param FunctionInterface $func
	 * @param int $i Parameter index
	 * @param bool $isSink True when backpropagating method links for a sink (and $taintedness is the taintedness of the
	 * sink); false when backpropagating variable links (and $taintedness is the new taintedness of the variable).
	 */
	public function withTaintAddedToMethodArgLinks(
		Taintedness $taintedness,
		FunctionInterface $func,
		int $i,
		bool $isSink
	): self {
		if ( !$this->nodes ) {
			return $this;
		}
		$ret = new self;
		foreach ( $this->nodes as $node ) {
			$lineTaint = $node->getEntry()->taintedness;
			$lineLinks = $node->getEntry()->links;
			if ( $lineLinks && $lineLinks->hasDataForFuncAndParam( $func, $i ) ) {
				$preservedTaint = $lineLinks->asPreservedTaintednessForFuncParam( $func, $i );
				$newTaint = $isSink
					? $preservedTaint->asTaintednessForBackpropError( $taintedness )
					: $preservedTaint->asTaintednessForVarBackpropError( $taintedness );
				$ret->nodes[] = new CausedByNode(
					$node->step,
					new CausedByEntry( $lineTaint->asMergedWith( $newTaint ), $lineLinks )
				);
			} else {
				$ret->nodes[] = new CausedByNode( $node->step, new CausedByEntry( $lineTaint, $lineLinks ) );
			}
		}
		return $ret;
	}

	public function forSinkBackprop( MethodLinks $links, FunctionInterface $func, int $param ): self {
		if ( !$this->nodes ) {
			return $this;
		}
		$ret = new self;
		foreach ( $this->nodes as $node ) {
			$newTaint = $node->getEntry()->taintedness
				->asYesToExecTaint()->appliedToLinksForBackprop( $links, $func, $param );
			if ( !$newTaint->isSafe() ) {
				$ret->nodes[] = new CausedByNode(
					$node->step,
					new CausedByEntry( $newTaint->asExecToYesTaint(), $node->getEntry()->links )
				);
			}
		}
		return $ret;
	}

	/**
	 * Returns a copy of $this with all taintedness and links moved at the given offset.
	 * @param Node|mixed $offset
	 */
	public function asAllMaybeMovedAtOffset( mixed $offset ): self {
		if ( !$this->nodes ) {
			return $this;
		}
		$ret = new self;
		foreach ( $this->nodes as $node ) {
			$ret->nodes[] = new CausedByNode(
				$node->step,
				new CausedByEntry(
					$node->getEntry()->taintedness->asMaybeMovedAtOffset( $offset ),
					$node->getEntry()->links?->asMaybeMovedAtOffset( $offset )
				)
			);
		}
		return $ret;
	}

	/**
	 * Returns a copy of $this with all taintedness and links moved inside keys.
	 */
	public function asAllMovedToKeys(): self {
		if ( !$this->nodes ) {
			return $this;
		}
		$ret = new self;
		foreach ( $this->nodes as $node ) {
			$ret->nodes[] = new CausedByNode(
				$node->step,
				new CausedByEntry(
					$node->getEntry()->taintedness->asMovedToKeys(),
					$node->getEntry()->links?->asMovedToKeys()
				)
			);
		}
		return $ret;
	}

	/**
	 * @param Node|mixed $dim
	 * @param bool $pushOffsetsInLinks
	 */
	public function getForDim( mixed $dim, bool $pushOffsetsInLinks = true ): self {
		if ( !$this->nodes ) {
			return $this;
		}
		$ret = new self;
		foreach ( $this->nodes as $node ) {
			$newTaint = $node->getEntry()->taintedness->getTaintednessForOffsetOrWhole( $dim );
			$newLinks = $node->getEntry()->links?->getForDim( $dim, $pushOffsetsInLinks );
			if ( $newLinks && $newLinks->isEmpty() ) {
				$newLinks = null;
			}
			if ( $newLinks || !$newTaint->isSafe() ) {
				$ret->nodes[] = new CausedByNode(
					$node->step,
					new CausedByEntry(
						$newTaint,
						$newLinks
					)
				);
			}
		}
		return $ret;
	}

	public function asAllCollapsed(): self {
		if ( !$this->nodes ) {
			return $this;
		}
		$ret = new self;
		foreach ( $this->nodes as $node ) {
			$ret->nodes[] = new CausedByNode(
				$node->step,
				new CausedByEntry(
					$node->getEntry()->taintedness->asCollapsed(),
					$node->getEntry()->links?->asCollapsed()
				)
			);
		}
		return $ret;
	}

	public function asAllValueFirstLevel(): self {
		if ( !$this->nodes ) {
			return $this;
		}
		$ret = new self;
		foreach ( $this->nodes as $node ) {
			$ret->nodes[] = new CausedByNode(
				$node->step,
				new CausedByEntry(
					$node->getEntry()->taintedness->asValueFirstLevel(),
					$node->getEntry()->links?->asValueFirstLevel()
				)
			);
		}
		return $ret;
	}

	public function asAllKeyForForeach(): self {
		if ( !$this->nodes ) {
			return $this;
		}
		$ret = new self;
		foreach ( $this->nodes as $node ) {
			$newTaint = $node->getEntry()->taintedness->asKeyForForeach();
			$newLinks = $node->getEntry()->links?->asKeyForForeach();
			if ( $newLinks && $newLinks->isEmpty() ) {
				$newLinks = null;
			}
			if ( $newLinks || !$newTaint->isSafe() ) {
				$ret->nodes[] = new CausedByNode( $node->step, new CausedByEntry( $newTaint, $newLinks ) );
			}
		}
		return $ret;
	}

	public function withOnlyLinks(): self {
		if ( !$this->nodes ) {
			return $this;
		}
		$ret = new self;
		$safeTaint = Taintedness::safeSingleton();
		foreach ( $this->nodes as $node ) {
			$lineLinks = $node->getEntry()->links;
			if ( $lineLinks && !$lineLinks->isEmpty() ) {
				$ret->nodes[] = new CausedByNode( $node->step, new CausedByEntry( $safeTaint, $lineLinks ) );
			}
		}
		return $ret;
	}

	/**
	 * @note this isn't a merge operation like array_merge. What this method does is:
	 * 1 - if $other is a subset of $this, leave $this as-is;
	 * 2 - update taintedness values in $this if the *lines* (not taint values) in $other
	 *   are a subset of the lines in $this;
	 * 3 - if an upper set of $this *lines* is also a lower set of $other *lines*, remove that upper
	 *   set from $this and merge the rest with $other;
	 * 4 - array_merge otherwise;
	 *
	 * Step 2 is very important, because otherwise, caused-by lines can grow exponentially if
	 * even a single taintedness value in $this changes.
	 *
	 * @param self $other
	 * @param int $dimDepth Only used for assignments; depth of the array index access on the LHS.
	 */
	public function asMergedWith( self $other, int $dimDepth = 0 ): self {
		$emptySingleton = self::emptySingleton();
		if ( $this === $emptySingleton ) {
			return $other;
		}
		if ( $other === $emptySingleton ) {
			return $this;
		}

		$ret = clone $this;

		if ( !$ret->nodes ) {
			$ret->nodes = $other->nodes;
			return $ret;
		}
		if ( !$other->nodes || self::getArraySubsetIdx( $ret->nodes, $other->nodes ) !== false ) {
			return $ret;
		}

		$baseLines = self::getSteps( $ret->nodes );
		$newLines = self::getSteps( $other->nodes );
		$subsIdx = self::getArraySubsetIdx( $baseLines, $newLines );

		if ( $subsIdx === false ) {
			// Try reversing the order to see if we get a better merge.
			// TODO This whole thing is horrible. We need a better way to merge caused-by lines programmatically
			$reverseSubsetIdx = self::getArraySubsetIdx( $newLines, $baseLines );
			if ( $reverseSubsetIdx !== false ) {
				[ $ret, $other ] = [ clone $other, $ret ];
				[ $baseLines, $newLines ] = [ $newLines, $baseLines ];
				$subsIdx = $reverseSubsetIdx;
			}
		}

		if ( $subsIdx !== false ) {
			foreach ( $other->nodes as $i => $otherNode ) {
				$curNode = $ret->nodes[$i + $subsIdx];
				$ret->nodes[$i + $subsIdx] = $curNode->withEntry(
					$curNode->getEntry()->asMergedWith( $otherNode->getEntry(), $dimDepth )
				);
			}
			return $ret;
		}

		$resultingLines = null;
		$baseLen = count( $ret->nodes );
		$newLen = count( $other->nodes );
		// NOTE: array_shift is O(n), and O(n^2) over all iterations, because it reindexes the whole array.
		// So reverse the arrays, that is O(n) twice, and use array_pop which is O(1) (O(n) for all iterations)
		$remaining = array_reverse( $baseLines );
		$newRev = array_reverse( $newLines );
		// Assuming the lines as posets with the "natural" order used by PHP (that is, not the keys):
		// since we're working with reversed arrays, remaining lines should be an upper set of the reversed
		// new lines; which is to say, a lower set of the non-reversed new lines.
		$expectedIndex = $newLen - $baseLen;
		do {
			if ( $expectedIndex >= 0 && self::getArraySubsetIdx( $newRev, $remaining ) === $expectedIndex ) {
				$startIdx = $baseLen - $newLen + $expectedIndex;
				for ( $j = $startIdx; $j < $baseLen; $j++ ) {
					$curNode = $ret->nodes[$j];
					$ret->nodes[$j] = $curNode->withEntry(
						$curNode->getEntry()->asMergedWith( $other->nodes[$j - $startIdx]->getEntry(), $dimDepth )
					);
				}
				$resultingLines = array_merge( $ret->nodes, array_slice( $other->nodes, $newLen - $expectedIndex ) );
				break;
			}
			array_pop( $remaining );
			$expectedIndex++;
		} while ( $remaining );
		$resultingLines ??= array_merge( $ret->nodes, $other->nodes );

		$ret->nodes = array_slice( $resultingLines, 0, self::LINES_HARD_LIMIT );

		return $ret;
	}

	/**
	 * @param list<CausedByNode> $nodes
	 * @return list<CausedByStep>
	 */
	private static function getSteps( array $nodes ): array {
		return array_map( static fn ( CausedByNode $node ): CausedByStep => $node->step, $nodes );
	}

	/**
	 * Check whether $needle is subset of $haystack, regardless of the keys, and returns
	 * the starting index of the subset in the $haystack array. If the subset occurs multiple
	 * times, this will just find the first one.
	 *
	 * @param list<CausedByNode>|list<CausedByStep> $haystack
	 * @param list<CausedByNode>|list<CausedByStep> $needle
	 * @return false|int False if not a subset, the starting index if it is.
	 * @note Use strict comparisons with the return value!
	 */
	private static function getArraySubsetIdx( array $haystack, array $needle ): bool|int {
		if ( !$needle || !$haystack ) {
			// For our needs, the empty array is not a subset of anything
			return false;
		}

		$needleLength = count( $needle );
		$haystackLength = count( $haystack );
		if ( $haystackLength < $needleLength ) {
			return false;
		}
		$curIdx = 0;
		foreach ( $haystack as $i => $el ) {
			$isEqual = $el instanceof CausedByNode ? $el->equals( $needle[$curIdx] ) : $el === $needle[$curIdx];
			if ( $isEqual ) {
				$curIdx++;
			} else {
				$curIdx = 0;
			}
			if ( $curIdx === $needleLength ) {
				return $i - ( $needleLength - 1 );
			}
		}
		return false;
	}

	/**
	 * Return a truncated, stringified representation of these lines to be used when reporting issues.
	 *
	 * @param Taintedness $sinkTaint Must have EXEC flags only.
	 * @param Taintedness $exprTaint Must have normal flags only.
	 * @param bool $isSinkError Whether this object refers to a sink (and not the expr)
	 */
	public function toStringForIssue( Taintedness $sinkTaint, Taintedness $exprTaint, bool $isSinkError ): string {
		$filteredSteps = $this->getRelevantLinesForTaintedness( $sinkTaint, $exprTaint, $isSinkError );
		if ( !$filteredSteps ) {
			return '';
		}

		// Find the lines with more than one step, so that these steps can be told apart in the output.
		$stepsByLine = [];
		foreach ( $filteredSteps as $step ) {
			$locationKey = $step->getLocationKey();
			if ( $locationKey !== null ) {
				$stepsByLine[$locationKey][spl_object_id( $step )] = true;
			}
		}
		$renderedSteps = [];
		foreach ( $filteredSteps as $step ) {
			$locationKey = $step->getLocationKey();
			$lineIsShared = $locationKey !== null && count( $stepsByLine[$locationKey] ) > 1;
			$renderedSteps[] = $step->toStringForIssue( $lineIsShared );
		}

		return ' (Caused by: ' . implode( '; ', $renderedSteps ) . ')';
	}

	/**
	 * @param Taintedness $sinkTaint With EXEC flags only.
	 * @param Taintedness $exprTaint With normal flags only.
	 * @param bool $isSinkError
	 * @return CausedByStep[]
	 */
	private function getRelevantLinesForTaintedness(
		Taintedness $sinkTaint,
		Taintedness $exprTaint,
		bool $isSinkError
	): array {
		$ret = [];
		foreach ( $this->nodes as $node ) {
			$lineTaint = $node->getEntry()->taintedness;
			$intersection = $isSinkError
				? Taintedness::intersectForSink( $lineTaint->asYesToExecTaint(), $exprTaint )
				: Taintedness::intersectForSink( $sinkTaint, $lineTaint );
			if ( !$intersection->isSafe() ) {
				$ret[] = $node->step;
			}
		}
		return $ret;
	}

	public function isEmpty(): bool {
		return $this->nodes === [];
	}

	/**
	 * @return CausedByStep[]
	 */
	public function toLinesArray(): array {
		return self::getSteps( $this->nodes );
	}

	/**
	 * @suppress PhanUnreferencedPublicMethod
	 * @codeCoverageIgnore
	 */
	public function toDebugString(): string {
		if ( $this === self::emptySingleton() ) {
			return '(empty)';
		}
		$r = [];
		foreach ( $this->nodes as $node ) {
			$r[] = $node->toDebugString( "\t" );
		}
		return "[\n" . implode( ",\n", $r ) . "\n]";
	}
}
