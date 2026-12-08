<?php declare( strict_types=1 );

namespace SecurityCheckPlugin;

use ast\Node;
use Closure;
use Phan\Language\Element\FunctionInterface;

/**
 * Value object used to store caused-by lines.
 * The lines are a graph: each node is a step, and there is only one node for each step in an object.
 *
 * In addition to nodes, each object stores a list of roots, which are the last steps of the flow; or in other words,
 * the steps nearest to the element (e.g. variable) that has these lines. When adding lines, the last new line becomes
 * the root, and the roots of the lines that give their value to the new lines (whose exact definition depends on the
 * public entry point used) become inputs of the new lines. In the sink lines of a parameter, the roots are the steps
 * where the value reaches the sink (see {@see self::withAddedSinkLines}).
 * For example, after `$a = $b;`, the root of the lines of `$a` is the assignment step. In `$a = $b . $c;`, the lines of
 * the RHS have two roots: the last steps of `$b` and `$c`. These roots then become the inputs of the assignment step.
 *
 * The edges go against the flow: each node points to its inputs and preceding lines, which come before it in the flow.
 * A node leads to the nodes that are reached when its edges are followed, so the roots lead to all the nodes that are
 * shown. The ancestors of a node are the nodes that it leads to (before it in the flow), and its descendants are the
 * nodes that lead to it (after it in the flow). Note that the graph may contain cycles, but those are broken upon
 * rendering.
 *
 * When emitting an issue, {@link CausedByGraphRenderer} renders the graph into a list of lines, starting from the
 * roots, in their order.
 *
 * See the causedby-graph-shape test for an example of the full graph.
 */
class CausedByLines {
	// Enforce a hard limit to handle complex graphs and accidental blowups
	private const LINES_HARD_LIMIT = 500;

	/**
	 * Nodes of the graph, keyed by their ID.
	 * @var array<int,CausedByNode>
	 */
	private array $nodes = [];

	/**
	 * IDs of the root nodes, in order.
	 * @var list<int>
	 */
	private array $roots = [];

	public static function emptySingleton(): self {
		static $singleton;
		if ( !$singleton ) {
			$singleton = new self();
		}
		return $singleton;
	}

	/**
	 * Adds the given lines to this object, after the current lines. The first new line gets the old roots as inputs,
	 * and each other new line gets the new line before it as input. A given line can already have a node
	 * in this object (for example, when the same code is analyzed again). This method does not make a second node for
	 * it: the new entry is merged into the existing node, but its inputs and preceding lines do not change, and it does
	 * not become a root. The next new line gets the roots as inputs, as if the line was not given. This prevents
	 * cycles, because the existing node can already be an ancestor of the roots.
	 * For example, with the roots R1 and R2 and the new lines A and B, the result is (in the order of the flow):
	 * ```
	 *   R1 ─┐
	 *       ├─> A ──> B
	 *   R2 ─┘
	 * ```
	 * Where B is now the (only) root.
	 * For lines that get their value from other lines, use {@see self::withAddedLinesFrom}
	 *
	 * @param CausedByStep[] $lines
	 * @param Taintedness $taintedness
	 * @param MethodLinks|null $links
	 */
	public function withAddedLines( array $lines, Taintedness $taintedness, ?MethodLinks $links = null ): self {
		if ( !$lines ) {
			return $this;
		}

		if ( $links && $links->isEmpty() ) {
			$links = null;
		}
		if ( !$links && $taintedness->isSafe() ) {
			return $this;
		}

		$ret = clone $this;
		$entry = new CausedByEntry( $taintedness, $links );
		foreach ( $lines as $line ) {
			$id = $line->getID();
			if ( isset( $ret->nodes[$id] ) ) {
				$ret->nodes[$id] = $ret->nodes[$id]->asMergedWith( new CausedByNode( $line, null, $entry ) );
			} elseif ( count( $ret->nodes ) < self::LINES_HARD_LIMIT ) {
				$ret->nodes[$id] = new CausedByNode( $line, null, $entry, $ret->roots );
				$ret->roots = [ $id ];
			}
		}

		return $ret;
	}

	/**
	 * Used on the lines of an argument, to add the sink lines of a parameter after the current lines.
	 * $calleeLines are the sink lines of the parameter $argIndex of $callee, when the given lines are an argument of a
	 * call to $callee. They are empty if the value is passed to a sink that has no lines, like `echo`.
	 *
	 * The returned object has all the nodes of $this and of $calleeLines, plus the given lines (unless the graph is
	 * full or the given taintedness is safe), as follows:
	 *  - Preceding lines: the current roots (the last steps of the argument, near the call site) become preceding lines
	 *    of the first given line, except for the roots that make a cycle. The last given line (or, if no line is added,
	 *    the current roots) becomes a preceding line of each line where the value enters the callee.
	 *  - Inputs: each given line after the first one gets the line before it as input, so they are shown in their order
	 *    after the current lines.
	 *  - Roots: the first of the following that isn't empty: 1) the roots of $calleeLines (i.e. the steps where the
	 *    value reaches the sink), 2) the last given line, or 3) the current roots if no line is added. The roots that
	 *    make a cycle stay roots, so that their lines are still shown.
	 * This uses preceding lines, not inputs, because the lines of the argument do not give the taintedness of the sink
	 * to the given lines. Also, a preceding line is shown only once, so the lines of an argument are shown only once
	 * when more than one call has them.
	 *
	 * For example, in:
	 * ```
	 *   function g( $x ) {
	 *     $y = $x;
	 *     echo $y;
	 *   }
	 *   function f( $p ) {
	 *     $a = $p;
	 *     g( $a );
	 *   }
	 * ```
	 * At `g( $a )` (which is itself the only given line), the current lines are the lines of `$a`, and $calleeLines are
	 * the sink lines of `$x` in `g`: the root `echo $y;` and its preceding line `$y = $x;`. The line of the call
	 * gets `$a = $p;` as preceding line, and it in turn becomes a preceding line of `$y = $x;`. The renderer will then
	 * show the sink lines of `$p` as: `$a = $p;`, `g( $a )`, `$y = $x;`, `echo $y;`.
	 *
	 * @param CausedByStep[] $lines
	 * @param Taintedness $taintedness
	 * @param CausedByLines $calleeLines
	 * @param FunctionInterface|null $callee Must be given if $calleeLines is not empty
	 * @param int|null $argIndex Must be given if $calleeLines is not empty
	 */
	public function withAddedSinkLines(
		array $lines,
		Taintedness $taintedness,
		self $calleeLines,
		?FunctionInterface $callee,
		?int $argIndex
	): self {
		$callLines = $this->withAddedCallLines( $lines, $taintedness );
		if ( !$calleeLines->nodes ) {
			return $callLines;
		}
		// If we have callee lines, we must also have the callee and the arg index
		assert( $callee !== null && $argIndex !== null );
		return $calleeLines->withArgLinesBeforeEntryLines(
			$callLines,
			$calleeLines->getSinkEntryIDs( $callee, $argIndex )
		);
	}

	/**
	 * Add $lines after the current lines, which become their preceding lines. See {@see self::withAddedSinkLines}.
	 *
	 * @param CausedByStep[] $lines
	 * @param Taintedness $taintedness
	 */
	private function withAddedCallLines( array $lines, Taintedness $taintedness ): self {
		if ( !$lines || $taintedness->isSafe() ) {
			return $this;
		}
		$lineIDs = array_map( static fn ( CausedByStep $line ): int => $line->getID(), $lines );
		[ $validRoots, $cycleRoots ] = $this->splitRootsForCycles( $this->roots, $lineIDs );
		$entry = new CausedByEntry( $taintedness, null );
		// $lines go in the order of the flow, but newChain() takes them from the last step of the flow to the first,
		// so reverse them.
		$reversedLines = array_reverse( $lines );
		$chain = self::newChain(
			$reversedLines,
			null,
			// @phan-suppress-next-line PhanUnusedPublicNoOverrideMethodParameter
			static fn ( CausedByStep $line ): CausedByEntry => $entry,
			[],
			$validRoots
		);
		$ret = $this->withoutRoots()->asMergedWith( $chain );
		if ( self::isChainCut( $ret, $chain ) ) {
			return $this;
		}
		if ( $cycleRoots ) {
			// The roots that make a cycle are not linked to the given lines. Keep them as roots, so that their lines
			// are still shown.
			$ret = clone $ret;
			$ret->roots = array_values( array_unique( array_merge( $ret->roots, $cycleRoots ) ) );
			$ret->removeRootsWithDescendantRoot();
		}
		return $ret;
	}

	/**
	 * Split $roots into the roots that can become preceding lines of the lines in $lineIDs, and the roots that already
	 * have one of these lines as an ancestor in this graph.
	 * A root of the second group is not made a preceding line of these lines, to avoid cycles (for example when the
	 * argument of a call already has the lines of an earlier call of the same function, see the causedby-call-cycle
	 * test).
	 * A root that is also in $lineIDs is in the second group only if another line in $lineIDs is its ancestor, or if
	 * it is in a cycle.
	 *
	 * @param list<int> $roots Must all be IDs of nodes in this object
	 * @param list<int> $lineIDs
	 * @return array{0:list<int>,1:list<int>} The roots that can be preceding lines, and the roots that make a cycle
	 */
	private function splitRootsForCycles( array $roots, array $lineIDs ): array {
		// A cycle is only possible if the line is already in the graph.
		$lineIDs = array_intersect_key( array_fill_keys( $lineIDs, true ), $this->nodes );
		if ( !$lineIDs ) {
			return [ $roots, [] ];
		}
		$validRoots = [];
		$cycleRoots = [];
		foreach ( $roots as $root ) {
			if ( array_intersect_key( $this->getAncestorIDs( $root ), $lineIDs ) ) {
				$cycleRoots[] = $root;
			} else {
				$validRoots[] = $root;
			}
		}
		return [ $validRoots, $cycleRoots ];
	}

	/**
	 * Used when a step gets its value from other lines, for example in an assignment or in a return statement.
	 * $inputs are the lines that give their value to the given lines (for example, the lines of the right-hand side
	 * of an assignment). $lines go from the last step of the flow to the first.
	 *
	 * The returned object has all the nodes of $this and of $inputs, plus the given lines (unless the graph is full or
	 * the given taintedness and links are safe/empty), as follows:
	 *  - Roots: the current roots, then the first given line. The roots of $inputs are no longer roots. A current
	 *    root that is also in $inputs is no longer a root either, because the first given line leads to it. For
	 *    example, in `return f();` inside the function f, the current roots would be an earlier return statements of f,
	 *    and the lines of the call `f()` already contain them.
	 *  - Inputs: each given line gets the next one as input, and the last given line gets the roots of $inputs.
	 *  - Preceding lines: none.
	 *  - Entries: the given lines get a "reverse" entry with $taintedness, so the taintedness comes before $inputs in
	 *    the output, and a "forward" entry with the links in $links that they do not already have, so the links
	 *    come after $inputs.
	 *
	 * If a given line already has a node in this object or in $inputs (e.g. when the same code is analyzed again),
	 * this method does not make a second node for it: the new entry and inputs are merged into the existing node.
	 * This method could create a cycle if a given line is already an ancestor of a root of $inputs.
	 *
	 * For example, with the current lines R (root) and A (its input), $inputs with roots I1 and I2, and the new
	 * lines [ L1, L2 ], the result is (in the order of the flow):
	 * ```
	 *   I1 ─┐
	 *       ├─> L2 ──> L1
	 *   I2 ─┘
	 *   A ──> R
	 * ```
	 * Where R and L1 are the roots, in this order. The new lines do not lead to the current lines (A), because the
	 * value of the new lines comes only from $inputs. For example, in `$a['y'] = $b;`, the current lines are the lines
	 * of the other offsets of $a, and $inputs are the lines of $b. The "reverse" entries of L1 and L2 are shown in the
	 * order of $lines (L1, L2, then the lines of $inputs), and their "forward" entries in the order of the flow (the
	 * lines of $inputs, then L2, L1).
	 *
	 * For lines that are added after the current lines, use {@see self::withAddedLines}.
	 *
	 * @param CausedByLines $inputs
	 * @param CausedByStep[] $lines
	 * @param Taintedness $taintedness
	 * @param MethodLinks|null $links
	 */
	public function withAddedLinesFrom(
		self $inputs,
		array $lines,
		Taintedness $taintedness,
		?MethodLinks $links = null
	): self {
		if ( $links && $links->isEmpty() ) {
			$links = null;
		}
		// The code below makes the roots of $inputs inputs of the new lines. But if there are no new lines, the inputs
		// would never be shown. So, keep their roots.
		if ( !$lines || ( !$links && $taintedness->isSafe() ) ) {
			return $this->asMergedWith( $inputs );
		}

		$getForwardEntry = $links
			// @phan-suppress-next-line PhanUnreferencedClosure https://github.com/phan/phan/issues/4572
			? fn ( CausedByStep $line ): ?CausedByEntry => $this->getNewLinksEntry( $line, $links, $inputs )
			: null;
		$chain = self::newChain(
			$lines,
			$taintedness->isSafe() ? null : new CausedByEntry( $taintedness, null ),
			$getForwardEntry,
			$inputs->roots,
			[]
		);
		// The lines in $inputs are only inputs of the new lines, not roots. The merge also removes the current roots
		// that the new lines lead to (via removeRootsWithDescendantRoot()).
		$ret = $this->asMergedWith( $inputs->withoutRoots()->asMergedWith( $chain ) );
		return self::isChainCut( $ret, $chain ) ? $this->asMergedWith( $inputs ) : $ret;
	}

	/**
	 * @return CausedByEntry|null An entry with the links in $links that $line does not already have in $this or in
	 *   $inputs, or null if there are no such links
	 */
	private function getNewLinksEntry( CausedByStep $line, MethodLinks $links, self $inputs ): ?CausedByEntry {
		$id = $line->getID();
		foreach ( [ $this, $inputs ] as $existing ) {
			$existingNode = $existing->nodes[$id] ?? null;
			if ( !$existingNode ) {
				continue;
			}
			foreach ( [ $existingNode->getReverseEntry(), $existingNode->getForwardEntry() ] as $existingEntry ) {
				$existingLinks = $existingEntry?->links;
				if ( $existingLinks ) {
					$links = $links->withoutShape( $existingLinks );
				}
			}
		}
		return $links->isEmpty() ? null : new CausedByEntry( Taintedness::safeSingleton(), $links );
	}

	/**
	 * Make a new object with a chain of nodes for $lines, which go from the last step of the flow to the first. The
	 * first line is the root. Each line has the next one as input, and the last line has $inputs and the given
	 * preceding lines.
	 * A line that is more than once in $lines gets only one node, at its first position. The given lines are removed
	 * from $inputs and $precedingLines, so that the chain has no cycles.
	 *
	 * For example, with $lines = [ L1, L2, L3 ], $inputs = [ I1, I2 ] and $precedingLines = [ P ]:
	 * ```
	 *   Node         Inputs    Preceding lines
	 *   L1 (root)    L2
	 *   L2           L3
	 *   L3           I1, I2    P
	 * ```
	 * The flow is: I1, I2 and P, in no defined order, then L3, then L2, then L1.
	 *
	 * @param non-empty-list<CausedByStep> $lines
	 * @param CausedByEntry|null $reverseEntry The "reverse" entry of each node
	 * @param Closure(CausedByStep):(CausedByEntry|null)|null $getForwardEntry Gives the "forward" entry of each node
	 * @param list<int> $inputs
	 * @param list<int> $precedingLines
	 */
	private static function newChain(
		array $lines,
		?CausedByEntry $reverseEntry,
		?Closure $getForwardEntry,
		array $inputs,
		array $precedingLines
	): self {
		$uniqueLines = [];
		foreach ( $lines as $line ) {
			$uniqueLines[$line->getID()] ??= $line;
		}
		$lineIDs = array_keys( $uniqueLines );
		$firstID = $lineIDs[0];

		$chain = new self;
		// Start from the end of the chain, which has $inputs as inputs and the preceding lines.
		$curInputs = array_values( array_diff( $inputs, $lineIDs ) );
		$curPrecedingLines = array_values( array_diff( $precedingLines, $lineIDs ) );
		foreach ( array_reverse( $uniqueLines, true ) as $id => $line ) {
			$chain->nodes[$id] = new CausedByNode(
				$line,
				$reverseEntry,
				$getForwardEntry ? $getForwardEntry( $line ) : null,
				$curInputs,
				$curPrecedingLines
			);
			$curInputs = [ $id ];
			$curPrecedingLines = [];
		}
		$chain->roots = [ $firstID ];
		return $chain;
	}

	/**
	 * Whether some nodes of $chain are missing from $merged, the result of merging $chain.
	 *
	 * This happens when the graph is full, because asMergedWith() doesn't add new nodes. A missing node breaks the
	 * chain, so no root leads to the lines before the chain in the flow (its inputs and preceding lines), and they
	 * aren't shown. So, when this returns true, the caller should not add $chain: instead, it should keep these
	 * lines with their own roots, as if the chain did not exist.
	 */
	private static function isChainCut( self $merged, self $chain ): bool {
		return (bool)array_diff_key( $chain->nodes, $merged->nodes );
	}

	/**
	 * Used at a function call, to turn a parameter's lines into lines for either the return value of the function, or
	 * an argument that is passed by reference and gets the value of this parameter.
	 * This object contains the preserved lines of the parameter (inside the function body), each with links. Here, each
	 * line gets the part of $argTaint that its links preserve as taintedness, and $argLinks in place of its links.
	 * $argLines are the lines of the argument itself (at the call site), and they come before the lines in the function
	 * body, so that a reader can "step into" the function call.
	 *
	 * This first makes a list of "entry lines", i.e. lines with links to the parameter that do not lead to another such
	 * line; or in other words, lines where the value of the parameter enters the function body.
	 * Then, the returned object has the mapped nodes of $this and the nodes of $argLines, as follows:
	 *  - Inputs and entries: as in this object, with their links mapped to taintedness and replaced by $argLinks as
	 *    described above. An entry that becomes empty (no taint and no links) is dropped. A node without entries is
	 *    then kept only if a node before it in the flow has an entry.
	 *  - Preceding lines: the roots of $argLines become preceding lines of each entry line, except for the roots that
	 *    make a cycle.
	 *  - Roots: keeps the roots of this object, then adds the roots of $argLines that did not become preceding lines of
	 *    any entry line (they would make a cycle with each entry line). No other root leads to these roots of
	 *    $argLines, so they stay roots to be shown.
	 *
	 * For example, in:
	 * ```
	 *   function f( $p ) {
	 *     $a = $p;         // Entry line
	 *     $b = $a . 'x';   // Not an entry line: it leads to `$a = $p;`
	 *     $c = $p;         // Entry line
	 *     return $b . $c;
	 *   }
	 *   $x = $_GET['x'];
	 *   echo f( $x );
	 * ```
	 * At the `f( $x )` line, `$x = $_GET['x'];` (root of $argLines) becomes a preceding line of the two entry lines.
	 * The result lines are then shown as: `$x = $_GET['x'];`, `$a = $p;`, `$b = $a . 'x';`, `$c = $p;`,
	 * `return $b . $c;`, stepping into the function, and with the preceding line shown only once.
	 *
	 * If the code then has:
	 * ```
	 *   $y = f( $x );
	 *   $z = f( $y );
	 * ```
	 * At `f( $y )`, the root of $argLines is `$y = f( $x );`. The entry lines are already its ancestors (from the
	 * earlier call), so it does not become their preceding line, and it stays a root. The root `return $b . $c;` is
	 * then removed, because `$y = f( $x );` already leads to it. Overall, the lines of the function are shown only
	 * once: `$y = f( $x );`, `$x = $_GET['x'];`, `$a = $p;`, etc.
	 *
	 * @param self $argLines Lines of the argument, and of the call
	 * @param Taintedness $argTaint
	 * @param MethodLinks $argLinks
	 * @param FunctionInterface $func
	 * @param int $param
	 */
	public function asPreservedForParameter(
		self $argLines,
		Taintedness $argTaint,
		MethodLinks $argLinks,
		FunctionInterface $func,
		int $param
	): self {
		$paramLines = $this->getMappedForArgument( $argTaint, $argLinks, $func, $param );
		if ( !$argLines->nodes || !$paramLines->nodes ) {
			return $argLines->asMergedWith( $paramLines );
		}

		// Entry lines are found using links in the original object, so account for lines dropped by the mapping.
		$entryIDs = $paramLines->getExistingIDs( $this->getParamEntryIDs( $func, $param ) );
		return $paramLines->withArgLinesBeforeEntryLines( $argLines, $entryIDs );
	}

	/**
	 * Used at a function call, on the lines of a non-local variable that has links to a parameter of the function (for
	 * example a property, if the function is a setter that sets it to the value of the parameter). $argLines are the
	 * lines of the argument, and of the call. Their roots become preceding lines of the entry lines of the parameter
	 * (see {@see self::asPreservedForParameter}), so that the lines of the argument and the lines in the function body
	 * are one path. Unlike {@see self::asPreservedForParameter}, this does not change the entries of this object.
	 *
	 * @param self $argLines Lines of the argument, and of the call
	 * @param FunctionInterface $func
	 * @param int $param
	 */
	public function withArgLinesBeforeParamEntryLines( self $argLines, FunctionInterface $func, int $param ): self {
		return $this->withArgLinesBeforeEntryLines( $argLines, $this->getParamEntryIDs( $func, $param ) );
	}

	/**
	 * Returns the nodes of $this and of $argLines. The roots of $argLines become preceding lines of the given entry
	 * lines, except for the roots that make a cycle. See {@see self::asPreservedForParameter} for the details.
	 *
	 * @param self $argLines
	 * @param list<int> $entryIDs IDs of nodes in $this
	 */
	private function withArgLinesBeforeEntryLines( self $argLines, array $entryIDs ): self {
		if ( !$entryIDs || !$argLines->nodes ) {
			// Without entry lines, the argument lines cannot be preceding lines of anything, so keep them as a
			// separate path, before the lines of the function. Without argument lines, there is nothing to add.
			return $argLines->asMergedWith( $this );
		}

		// Add argument lines as preceding lines later, temporarily removing them from roots.
		$ret = clone $this->asMergedWith( $argLines->withoutRoots() );
		$argRoots = $ret->getExistingIDs( $argLines->roots );
		$unusedArgRoots = $argRoots;
		foreach ( $entryIDs as $entryID ) {
			// An argument line can make a cycle when the function is called again with an argument that has the
			// lines of an earlier call.
			$entryArgRoots = $ret->splitRootsForCycles( $argRoots, [ $entryID ] )[0];
			$ret->nodes[$entryID] = $ret->nodes[$entryID]->withAddedPrecedingLines( $entryArgRoots );
			$unusedArgRoots = array_diff( $unusedArgRoots, $entryArgRoots );
		}
		if ( $unusedArgRoots ) {
			// Keep the argument lines that are not an input of any line as roots, so that they are not lost.
			$ret->roots = array_values( array_unique( array_merge( $ret->roots, $unusedArgRoots ) ) );
		}
		$ret->removeRootsWithDescendantRoot();
		return $ret;
	}

	/**
	 * Like {@see self::asPreservedForParameter}, but for a parameter that is passed by reference: the value of the
	 * argument goes into the function, and comes back to the same argument at the line of the call. This object has
	 * the lines of the parameter at the end of the function, and they are mapped in the same way.
	 * The differences are:
	 *  - The lines of the argument do not become preceding lines of the entry lines. They stay as they are, with their
	 *    roots, as the current lines of {@see self::withAddedLinesFrom}.
	 *  - $callLines are added with $callTaint, and they get their value from the mapped lines.
	 * The lines are then shown in this order: the lines of the argument before the call, then the line of the call,
	 * then the lines in the function body.
	 *
	 * For example, in:
	 * ```
	 *   function f( &$p ) {
	 *     $p = $p . $_GET['b'];
	 *   }
	 *   $a = $_GET['a'];
	 *   f( $a );
	 *   echo $a;
	 * ```
	 * After `f( $a )`, the lines of `$a` are shown as: `$a = $_GET['a'];`, `f( $a )`, `$p = $p . $_GET['b'];`.
	 * The caller gives $callLines only if the function adds taintedness of its own to the argument (here,
	 * `$_GET['b']`). Without it, $callLines is empty, and the line of the call is not shown.
	 *
	 * @param self $argLines Lines of the argument before the call
	 * @param CausedByStep[] $callLines
	 * @param Taintedness $callTaint
	 * @param Taintedness $argTaint
	 * @param MethodLinks $argLinks
	 * @param FunctionInterface $func
	 * @param int $param
	 */
	public function asPreservedForRefArgument(
		self $argLines,
		array $callLines,
		Taintedness $callTaint,
		Taintedness $argTaint,
		MethodLinks $argLinks,
		FunctionInterface $func,
		int $param
	): self {
		$paramLines = $this->getMappedForArgument( $argTaint, $argLinks, $func, $param );
		// The lines of the call get their value from the lines of the parameter.
		return $argLines->withAddedLinesFrom( $paramLines, $callLines, $callTaint );
	}

	/**
	 * If this object represents the caused-by lines for a given function parameter, return the lines with the
	 * taintedness and the links that they have for an argument with the given taintedness and links.
	 */
	private function getMappedForArgument(
		Taintedness $argTaint,
		MethodLinks $argLinks,
		FunctionInterface $func,
		int $param
	): self {
		$argHasLinks = !$argLinks->isEmpty();
		return $this->withMappedEntries(
			static function ( Taintedness $eTaint, ?MethodLinks $eLinks ) use (
				$argTaint, $argLinks, $func, $param, $argHasLinks
			): ?CausedByEntry {
				if ( !$eLinks ) {
					return new CausedByEntry( $eTaint, $argLinks );
				}
				$preservedTaint = $eLinks->asPreservedTaintednessForFuncParam( $func, $param )
					->asTaintednessForArgument( $argTaint );
				$newTaint = $eTaint->asMergedWith( $preservedTaint );
				return $argHasLinks || !$newTaint->isSafe() ? new CausedByEntry( $newTaint, $argLinks ) : null;
			}
		);
	}

	/**
	 * If this object represents the caused-by lines for a given function argument, apply the effect of a method call
	 * that preserves the given taintedness.
	 */
	public function asPreservedForArgument(
		PreservedTaintedness $preservedTaint
	): self {
		return $this->withMappedEntries(
			static function ( Taintedness $eTaint ) use ( $preservedTaint ): ?CausedByEntry {
				$newTaint = $preservedTaint->asTaintednessForArgument( $eTaint );
				// TODO: Pass appropriate links through, see I1bd8ae302e91a2b6b951953bc321ea6ae89d5955
				return $newTaint->isSafe() ? null : new CausedByEntry( $newTaint, null );
			}
		);
	}

	/**
	 * Returns a copy of $this, where the taintedness and the links of each entry have no data for the known offsets of
	 * $taintedness. Use it when an operation removes these offsets, e.g. for the right operand of an array addition:
	 * the known offsets of the left operand replace these offsets.
	 */
	public function asAllWithoutKnownKeysFrom( Taintedness $taintedness ): self {
		return $this->withMappedEntries(
			static fn ( Taintedness $eTaint, ?MethodLinks $eLinks ): CausedByEntry => new CausedByEntry(
				$eTaint->withoutKnownKeysFrom( $taintedness ),
				$eLinks?->withoutKnownKeysFrom( $taintedness )
			)
		);
	}

	/**
	 * @param Taintedness $taintedness
	 * @todo Migrate callers to asPreservedForArgument and drop this.
	 */
	public function asIntersectedWithTaintedness( Taintedness $taintedness ): self {
		$curTaint = $taintedness->get();
		return $this->withMappedEntries(
			static function ( Taintedness $eTaint, ?MethodLinks $eLinks ) use ( $curTaint ): CausedByEntry {
				$newTaint = $curTaint !== SecurityCheckPlugin::NO_TAINT
					? $eTaint->withOnly( $curTaint )
					: Taintedness::safeSingleton();
				return new CausedByEntry( $newTaint, $eLinks );
			}
		);
	}

	public function asFilteredForFuncAndParam( FunctionInterface $func, int $param ): self {
		$safeTaint = Taintedness::safeSingleton();
		return $this->withMappedEntries(
			/** @unused-param $eTaint */
			static function ( Taintedness $eTaint, ?MethodLinks $eLinks ) use (
				$func, $param, $safeTaint
			): ?CausedByEntry {
				return $eLinks && $eLinks->hasDataForFuncAndParam( $func, $param )
					? new CausedByEntry( $safeTaint, $eLinks )
					: null;
			}
		);
	}

	public function getLinesForGenericReturn(): self {
		return $this->withMappedEntries(
			static function ( Taintedness $eTaint ): ?CausedByEntry {
				// For generic lines, links don't matter
				return $eTaint->isSafe() ? null : new CausedByEntry( $eTaint, null );
			}
		);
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
		return $this->withMappedEntries(
			static function ( Taintedness $eTaint, ?MethodLinks $eLinks ) use (
				$taintedness, $func, $i, $isSink
			): CausedByEntry {
				if ( !$eLinks || !$eLinks->hasDataForFuncAndParam( $func, $i ) ) {
					return new CausedByEntry( $eTaint, $eLinks );
				}
				$preservedTaint = $eLinks->asPreservedTaintednessForFuncParam( $func, $i );
				$newTaint = $isSink
					? $preservedTaint->asTaintednessForBackpropError( $taintedness )
					: $preservedTaint->asTaintednessForVarBackpropError( $taintedness );
				return new CausedByEntry( $eTaint->asMergedWith( $newTaint ), $eLinks );
			}
		);
	}

	public function forSinkBackprop( MethodLinks $links, FunctionInterface $func, int $param ): self {
		return $this->withMappedEntries(
			static function ( Taintedness $eTaint, ?MethodLinks $eLinks ) use (
				$links, $func, $param
			): ?CausedByEntry {
				$newTaint = $eTaint->asYesToExecTaint()->appliedToLinksForBackprop( $links, $func, $param );
				return $newTaint->isSafe() ? null : new CausedByEntry( $newTaint->asExecToYesTaint(), $eLinks );
			}
		);
	}

	/**
	 * Returns a copy of $this with all taintedness and links moved at the given offset.
	 * @param Node|mixed $offset
	 */
	public function asAllMaybeMovedAtOffset( mixed $offset ): self {
		return $this->withMappedEntries(
			static fn ( Taintedness $eTaint, ?MethodLinks $eLinks ): CausedByEntry => new CausedByEntry(
				$eTaint->asMaybeMovedAtOffset( $offset ),
				$eLinks?->asMaybeMovedAtOffset( $offset )
			)
		);
	}

	/**
	 * Returns a copy of $this with all taintedness and links moved inside keys.
	 */
	public function asAllMovedToKeys(): self {
		return $this->withMappedEntries(
			static fn ( Taintedness $eTaint, ?MethodLinks $eLinks ): CausedByEntry => new CausedByEntry(
				$eTaint->asMovedToKeys(),
				$eLinks?->asMovedToKeys()
			)
		);
	}

	/**
	 * @param Node|mixed $dim
	 * @param bool $pushOffsetsInLinks
	 */
	public function getForDim( mixed $dim, bool $pushOffsetsInLinks = true ): self {
		return $this->withMappedEntries(
			static function ( Taintedness $eTaint, ?MethodLinks $eLinks ) use (
				$dim, $pushOffsetsInLinks
			): ?CausedByEntry {
				$newTaint = $eTaint->getTaintednessForOffsetOrWhole( $dim );
				$newLinks = $eLinks?->getForDim( $dim, $pushOffsetsInLinks );
				if ( $newLinks && $newLinks->isEmpty() ) {
					$newLinks = null;
				}
				return $newLinks || !$newTaint->isSafe() ? new CausedByEntry( $newTaint, $newLinks ) : null;
			}
		);
	}

	public function asAllCollapsed(): self {
		return $this->withMappedEntries(
			static fn ( Taintedness $eTaint, ?MethodLinks $eLinks ): CausedByEntry => new CausedByEntry(
				$eTaint->asCollapsed(),
				$eLinks?->asCollapsed()
			)
		);
	}

	/**
	 * Returns a copy of $this with the taintedness of each entry changed by {@see Taintedness::withoutKeys}.
	 * MethodLinks has no method for the same change, so the links of each entry are collapsed.
	 */
	public function asAllWithoutKeys(): self {
		return $this->withMappedTaintAndCollapsedLinks(
			static fn ( Taintedness $eTaint ): Taintedness => $eTaint->withoutKeys()
		);
	}

	/**
	 * Returns a copy of $this with the taintedness of each entry changed by
	 * {@see Taintedness::asKnownKeysMadeUnknown}. MethodLinks has no method for the same change, so the links of each
	 * entry are collapsed.
	 */
	public function asAllKnownKeysMadeUnknown(): self {
		return $this->withMappedTaintAndCollapsedLinks(
			static fn ( Taintedness $eTaint ): Taintedness => $eTaint->asKnownKeysMadeUnknown()
		);
	}

	/**
	 * Returns a copy of $this with the taintedness of each entry changed by
	 * {@see Taintedness::asKnownIntKeysMadeUnknown}. MethodLinks has no method for the same change, so the links of
	 * each entry are collapsed.
	 */
	public function asAllKnownIntKeysMadeUnknown(): self {
		return $this->withMappedTaintAndCollapsedLinks(
			static fn ( Taintedness $eTaint ): Taintedness => $eTaint->asKnownIntKeysMadeUnknown()
		);
	}

	/**
	 * Returns a copy of $this where each entry with SQL taintedness also has SQL_NUMKEY taintedness on the whole
	 * value. Use it for the lines of a value that gets numeric keys, like the taintedness of the value.
	 */
	public function asAllWithNumkeyForSQL(): self {
		return $this->withMappedEntries(
			static fn ( Taintedness $eTaint, ?MethodLinks $eLinks ): CausedByEntry => new CausedByEntry(
				$eTaint->has( SecurityCheckPlugin::SQL_TAINT )
					? $eTaint->with( SecurityCheckPlugin::SQL_NUMKEY_TAINT )
					: $eTaint,
				$eLinks
			)
		);
	}

	/**
	 * @param callable(Taintedness):Taintedness $taintMapper
	 */
	private function withMappedTaintAndCollapsedLinks( callable $taintMapper ): self {
		return $this->withMappedEntries(
			static fn ( Taintedness $eTaint, ?MethodLinks $eLinks ): CausedByEntry => new CausedByEntry(
				$taintMapper( $eTaint ),
				$eLinks?->asCollapsed()
			)
		);
	}

	public function asAllValueFirstLevel(): self {
		return $this->withMappedEntries(
			static fn ( Taintedness $eTaint, ?MethodLinks $eLinks ): CausedByEntry => new CausedByEntry(
				$eTaint->asValueFirstLevel(),
				$eLinks?->asValueFirstLevel()
			)
		);
	}

	public function asAllKeyForForeach(): self {
		return $this->withMappedEntries(
			static function ( Taintedness $eTaint, ?MethodLinks $eLinks ): ?CausedByEntry {
				$newTaint = $eTaint->asKeyForForeach();
				$newLinks = $eLinks?->asKeyForForeach();
				if ( $newLinks && $newLinks->isEmpty() ) {
					$newLinks = null;
				}
				return $newLinks || !$newTaint->isSafe() ? new CausedByEntry( $newTaint, $newLinks ) : null;
			}
		);
	}

	public function withOnlyLinks(): self {
		$safeTaint = Taintedness::safeSingleton();
		return $this->withMappedEntries(
			/** @unused-param $eTaint */
			static function ( Taintedness $eTaint, ?MethodLinks $eLinks ) use ( $safeTaint ): ?CausedByEntry {
				return $eLinks && !$eLinks->isEmpty() ? new CausedByEntry( $safeTaint, $eLinks ) : null;
			}
		);
	}

	/**
	 * Used for an assignment to an offset of a local variable, on the current lines of the variable. Returns a copy
	 * of $this where each entry loses the known offsets that the assignment replaces (see
	 * {@see Taintedness::withoutKeysReplacedBy} and {@see MethodLinks::withoutKeysReplacedBy}).
	 *
	 * @param Taintedness $rightTaint Taintedness of the RHS, moved at the offsets of the LHS
	 * @param MethodLinks $rightLinks Links of the RHS, moved at the offsets of the LHS
	 * @param int $dimDepth Depth of the array index access on the LHS
	 */
	public function withoutKeysReplacedBy( Taintedness $rightTaint, MethodLinks $rightLinks, int $dimDepth ): self {
		return $this->withMappedEntries(
			static function ( Taintedness $eTaint, ?MethodLinks $eLinks ) use (
				$rightTaint, $rightLinks, $dimDepth
			): CausedByEntry {
				$newLinks = $eLinks?->withoutKeysReplacedBy( $rightLinks, $dimDepth );
				if ( $newLinks && $newLinks->isEmpty() ) {
					$newLinks = null;
				}
				return new CausedByEntry( $eTaint->withoutKeysReplacedBy( $rightTaint, $dimDepth ), $newLinks );
			}
		);
	}

	/**
	 * Returns the union of $this and $other. A step that is in both objects has one node, with the data and the
	 * inputs of both. The roots of $other come after the roots of $this.
	 */
	public function asMergedWith( self $other ): self {
		if ( !$this->nodes ) {
			return $other;
		}
		if ( !$other->nodes ) {
			return $this;
		}

		$ret = clone $this;
		$hasDroppedNodes = false;
		foreach ( $other->nodes as $id => $otherNode ) {
			if ( isset( $ret->nodes[$id] ) ) {
				$ret->nodes[$id] = $ret->nodes[$id]->asMergedWith( $otherNode );
			} elseif ( count( $ret->nodes ) < self::LINES_HARD_LIMIT ) {
				$ret->nodes[$id] = $otherNode;
			} else {
				$hasDroppedNodes = true;
			}
		}

		$newRoots = array_diff( $other->roots, $ret->roots );
		if ( $newRoots ) {
			$ret->roots = array_merge( $ret->roots, $newRoots );
		}

		if ( $hasDroppedNodes ) {
			$ret->removeDanglingIDs();
		}
		if ( $newRoots ) {
			$ret->removeRootsWithDescendantRoot();
		}

		return $ret;
	}

	/**
	 * Returns a copy of $this, where $mapper changes each entry. If $mapper returns null or an empty entry, the
	 * entry is removed. Nodes without entries are then kept only if a node before them in the flow has an entry.
	 *
	 * @param callable(Taintedness,MethodLinks|null):(CausedByEntry|null) $mapper
	 */
	private function withMappedEntries( callable $mapper ): self {
		if ( !$this->nodes ) {
			return $this;
		}
		$ret = clone $this;
		$hasNewEmptyNodes = false;
		foreach ( $ret->nodes as $id => $node ) {
			$newNode = $node->withMappedEntries( $mapper );
			// Only a node without entries can become useless.
			$hasNewEmptyNodes = $hasNewEmptyNodes || ( $node->hasEntries() && !$newNode->hasEntries() );
			$ret->nodes[$id] = $newNode;
		}
		if ( $hasNewEmptyNodes ) {
			$ret->removeUselessNodes();
			if ( !$ret->nodes ) {
				return self::emptySingleton();
			}
		}
		return $ret;
	}

	/**
	 * Returns a copy of $this without roots. Use it for lines that are only inputs of other lines.
	 */
	private function withoutRoots(): self {
		if ( !$this->roots ) {
			return $this;
		}
		$ret = clone $this;
		$ret->roots = [];
		return $ret;
	}

	/**
	 * Remove all nodes that have no entries, AND that have no node with entries before them in the flow.
	 */
	private function removeUselessNodes(): void {
		$withEntries = [];
		foreach ( $this->nodes as $id => $node ) {
			if ( $node->hasEntries() ) {
				$withEntries[$id] = true;
			}
		}

		$graphSize = count( $this->nodes );
		if ( count( $withEntries ) === $graphSize ) {
			return;
		}

		// Use `+` to get a list of unique values.
		$useful = $withEntries + $this->getDescendantIDs( $withEntries );

		if ( count( $useful ) === $graphSize ) {
			return;
		}
		$this->nodes = array_intersect_key( $this->nodes, $useful );
		$this->removeDanglingIDs();
	}

	/**
	 * Remove the IDs of nodes that do not exist from inputs, preceding lines, and roots.
	 */
	private function removeDanglingIDs(): void {
		$nodeExists = fn ( int $i ): bool => isset( $this->nodes[$i] );
		foreach ( $this->nodes as $id => $node ) {
			foreach ( $node->getInputsAndPrecedingLines() as $inputID ) {
				if ( !isset( $this->nodes[$inputID] ) ) {
					$this->nodes[$id] = $node->withFilteredInputsAndPrecedingLines( $nodeExists );
					break;
				}
			}
		}
		$this->roots = $this->getExistingIDs( $this->roots );
	}

	/**
	 * @param list<int> $ids
	 * @return list<int> The IDs in $ids of nodes that exist in this object
	 */
	private function getExistingIDs( array $ids ): array {
		return array_values( array_filter( $ids, fn ( int $i ): bool => isset( $this->nodes[$i] ) ) );
	}

	/**
	 * Remove the roots that are also ancestors of a different root, to avoid showing them twice.
	 * If two roots are ancestors of each other, both are kept.
	 */
	private function removeRootsWithDescendantRoot(): void {
		if ( count( $this->roots ) < 2 ) {
			return;
		}
		$ancestors = [];
		foreach ( $this->roots as $rootID ) {
			$ancestors[$rootID] = $this->getAncestorIDs( $rootID );
		}
		$newRoots = [];
		foreach ( $this->roots as $rootID ) {
			$hasDescendantRoot = false;
			foreach ( $this->roots as $otherRootID ) {
				if ( isset( $ancestors[$otherRootID][$rootID] ) && !isset( $ancestors[$rootID][$otherRootID] ) ) {
					$hasDescendantRoot = true;
					break;
				}
			}
			if ( !$hasDescendantRoot ) {
				$newRoots[] = $rootID;
			}
		}
		$this->roots = $newRoots;
	}

	/**
	 * If this object has the sink lines of a parameter, get the lines that the lines of an argument must come before,
	 * at a call to the function (see {@see self::withAddedSinkLines}). In addition to the entry lines of the parameter
	 * (from {@link self::getParamEntryIDs}), these also include sink lines, which have no links. For example, with the
	 * sink lines of `$x` in:
	 * ```
	 *   function g( $x ) {
	 *     $y = $x;
	 *     echo $y;
	 *     echo $x;
	 *     h( $x );
	 *     g( $x . 'a' );
	 *   }
	 * ```
	 * The returned lines are:
	 *  - The entry lines: `$y = $x;`. `echo $y;` is not one, because it leads to `$y = $x;`.
	 *  - The lines without links, inputs and preceding lines. A sink line has no links, so a sink line that uses the
	 *    parameter directly has none of these: `echo $x;`; `h( $x );`, which is a preceding line of the lines of `h`;
	 *    and the recursive call `g( $x . 'a' );`.
	 *  - The roots that are not in the two groups above and do not lead to a line in them, so that each root is a
	 *    returned line or leads to one. Usually, each root already is or leads to a line of the two groups above; this
	 *    is a fallback, for example when the graph is full and a line between a root and the parameter was not added.
	 *
	 * @return list<int>
	 */
	private function getSinkEntryIDs( FunctionInterface $func, int $param ): array {
		$entryIDSet = array_fill_keys( $this->getParamEntryIDs( $func, $param ), true );

		foreach ( $this->nodes as $id => $node ) {
			if ( !$node->getInputsAndPrecedingLines() && !$node->hasLinks() ) {
				$entryIDSet[$id] = true;
			}
		}

		// Make a copy so that we check against the first two groups only, and not the roots added here, so the result
		// does not depend on the order of the roots.
		$sinkEntryIDSet = $entryIDSet;
		foreach ( $this->roots as $rootID ) {
			if (
				!isset( $entryIDSet[$rootID] ) &&
				!array_intersect_key( $this->getAncestorIDs( $rootID ), $entryIDSet )
			) {
				$sinkEntryIDSet[$rootID] = true;
			}
		}
		return array_keys( $sinkEntryIDSet );
	}

	/**
	 * If this object represents parameter lines, get a list of "entry lines" of the given parameter: the lines with
	 * links to the parameter that do not lead to another such line. That is, where the value of the parameter enters
	 * the function body.
	 *
	 * @return list<int>
	 */
	private function getParamEntryIDs( FunctionInterface $func, int $param ): array {
		$linkedNodes = [];
		foreach ( $this->nodes as $id => $node ) {
			if ( $node->hasLinksForParam( $func, $param ) ) {
				$linkedNodes[$id] = true;
			}
		}
		return array_keys( array_diff_key( $linkedNodes, $this->getDescendantIDs( $linkedNodes ) ) );
	}

	/**
	 * Given a list of start nodes, returns the nodes that come after them in the flow, i.e. those that have one of the
	 * start nodes as an input or preceding line on a path. Start nodes themselves are included only if another start
	 * node leads to them, or if they are in a cycle.
	 *
	 * @param array<int,true> $startIDs
	 * @return array<int,true>
	 */
	private function getDescendantIDs( array $startIDs ): array {
		$nextNodesByInput = [];
		foreach ( $this->nodes as $id => $node ) {
			foreach ( $node->getInputsAndPrecedingLines() as $inputID ) {
				$nextNodesByInput[$inputID][] = $id;
			}
		}
		$ret = [];
		$toVisit = array_keys( $startIDs );
		while ( $toVisit ) {
			$cur = array_pop( $toVisit );
			foreach ( $nextNodesByInput[$cur] ?? [] as $nextID ) {
				if ( !isset( $ret[$nextID] ) ) {
					$ret[$nextID] = true;
					$toVisit[] = $nextID;
				}
			}
		}
		return $ret;
	}

	/**
	 * @return array<int,true> IDs of all the nodes that are inputs or preceding lines of the given node, directly or
	 *   indirectly.
	 */
	private function getAncestorIDs( int $id ): array {
		$ret = [];
		$toVisit = [ $id ];
		while ( $toVisit ) {
			$cur = array_pop( $toVisit );
			foreach ( $this->nodes[$cur]->getInputsAndPrecedingLines() as $inputID ) {
				if ( !isset( $ret[$inputID] ) ) {
					$ret[$inputID] = true;
					$toVisit[] = $inputID;
				}
			}
		}
		return $ret;
	}

	/**
	 * Get a list of steps from this graph, in the order to show them in issue messages, filtered by the given callback.
	 *
	 * @param Closure(Taintedness):bool $isRelevant Whether an entry with the given taintedness must be shown
	 * @return list<CausedByStep>
	 */
	private function getStepsList( Closure $isRelevant ): array {
		return ( new CausedByGraphRenderer( $this->nodes, $this->roots, $isRelevant ) )->getSteps();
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
				$stepsByLine[$locationKey][$step->getID()] = true;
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
		$isRelevant = static function ( Taintedness $lineTaint ) use ( $sinkTaint, $exprTaint, $isSinkError ): bool {
			$intersection = $isSinkError
				? Taintedness::intersectForSink( $lineTaint->asYesToExecTaint(), $exprTaint )
				: Taintedness::intersectForSink( $sinkTaint, $lineTaint );
			return !$intersection->isSafe();
		};
		return $this->getStepsList( $isRelevant );
	}

	public function isEmpty(): bool {
		return $this->nodes === [];
	}

	/**
	 * @return CausedByStep[]
	 */
	public function toLinesArray(): array {
		return $this->getStepsList( static fn (): bool => true );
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
		foreach ( $this->nodes as $id => $node ) {
			$r[] = $node->toDebugString( in_array( $id, $this->roots, true ), $this->nodes, "\t" );
		}
		return "[\n" . implode( ",\n", $r ) . "\n]";
	}
}
