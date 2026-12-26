<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Smt;

/**
 * SMT terms over PHP arrays: ordered maps from int or string keys to values of one sort.
 *
 * An array is `(mk_array keys values positions count next)`: `keys` and `values` hold the entries by position
 * in insertion order, `positions` maps a key to its position, `count` is the number of entries and `next` is
 * PHP's next free element: PHP_INT_MIN until an int key is inserted, then one more than the largest int key,
 * saturating at PHP_INT_MAX. A key is present when its position is below the count and the key stored there is
 * that key, so slots beyond the count and stale positions never matter. Removing an entry shifts the following
 * entries down, so positions stay dense and equal arrays have equal positions.
 *
 * The builders bind every compound operand once with a let, so terms grow linearly with nested operations.
 */
final class PhpArraySmt
{
    private const int MIN = PHP_INT_MIN;

    private const int MAX = PHP_INT_MAX;

    /**
     * Lists the datatype declarations the terms use, after those of SmtBuilder::preamble()'s Nullable.
     *
     * @return list<string> SMT-LIB declarations.
     */
    public static function declarations(): array
    {
        return [
            '(declare-datatypes () ((Key (ikey (key_int Int)) (skey (key_str String)))))',
            '(declare-datatypes (V) ((PhpArray (mk_array (arr_keys (Array Int Key)) (arr_values (Array Int V)) (arr_pos (Array Key Int)) (arr_count Int) (arr_next Int)))))',
        ];
    }

    /**
     * Builds the list of the given values, as an array literal without keys creates it.
     *
     * @param list<string> $values SMT terms of the values in order.
     * @param string $valueSort SMT sort of the values.
     * @return string SMT term.
     */
    public static function listOf(array $values, string $valueSort): string
    {
        $entries = array_map(static fn (int $index, string $value): array => [self::intKey((string) $index), $value], array_keys($values), $values);

        return self::literal($entries, $valueSort, $values === [] ? self::MIN : count($values));
    }

    /**
     * Builds an array of given entries.
     *
     * @param list<array{string, string}> $entries Distinct keys as SMT terms of sort Key, and values, in order.
     * @param string $valueSort SMT sort of the values.
     * @param int $next Next key PHP would append with, `PHP_INT_MIN` before the first integer key.
     * @return string SMT array term.
     */
    public static function literal(array $entries, string $valueSort, int $next): string
    {
        $keys = '((as const (Array Int Key)) (ikey 0))';
        $stored = self::noValues($valueSort);
        $positions = '((as const (Array Key Int)) (- 1))';
        foreach ($entries as $index => [$key, $value]) {
            $keys = SmtBuilder::apply('store', $keys, (string) $index, $key);
            $stored = SmtBuilder::apply('store', $stored, (string) $index, $value);
            $positions = SmtBuilder::apply('store', $positions, $key, (string) $index);
        }

        return self::make($valueSort, $keys, $stored, $positions, (string) count($entries), SmtBuilder::integer($next));
    }

    /**
     * Returns the sort of arrays whose values have a sort.
     *
     * @param string $valueSort SMT sort of the values.
     * @return string SMT sort.
     */
    public static function sort(string $valueSort): string
    {
        return "(PhpArray {$valueSort})";
    }

    /**
     * Builds the empty array, as `[]` creates it.
     *
     * @param string $valueSort SMT sort of the values.
     * @return string SMT term.
     */
    public static function empty(string $valueSort): string
    {
        return self::make(
            $valueSort,
            "((as const (Array Int Key)) (ikey 0))",
            self::noValues($valueSort),
            '((as const (Array Key Int)) (- 1))',
            '0',
            SmtBuilder::integer(self::MIN),
        );
    }

    /**
     * Re-sorts an array known to be empty, keeping its next free element.
     *
     * @param string $array SMT term of an empty array.
     * @param string $valueSort SMT sort of the new values.
     * @return string SMT term.
     */
    public static function emptyAs(string $array, string $valueSort): string
    {
        return self::bind([$array], static fn (string $a): string => self::make(
            $valueSort,
            "(arr_keys {$a})",
            self::noValues($valueSort),
            "(arr_pos {$a})",
            "(arr_count {$a})",
            "(arr_next {$a})",
        ));
    }

    /**
     * Returns the number of entries.
     *
     * @param string $array SMT array term.
     * @return string Integer SMT term.
     */
    public static function count(string $array): string
    {
        return "(arr_count {$array})";
    }

    /**
     * Returns the key at a position.
     *
     * @param string $array SMT array term.
     * @param string $position Integer SMT term.
     * @return string Key SMT term.
     */
    public static function keyAt(string $array, string $position): string
    {
        return "(select (arr_keys {$array}) {$position})";
    }

    /**
     * Returns the value at a position.
     *
     * @param string $array SMT array term.
     * @param string $position Integer SMT term.
     * @return string Value SMT term.
     */
    public static function valueAt(string $array, string $position): string
    {
        return "(select (arr_values {$array}) {$position})";
    }

    /**
     * Builds the condition that a key is present.
     *
     * @param string $array SMT array term.
     * @param string $key Key SMT term.
     * @return string Boolean SMT term.
     */
    public static function has(string $array, string $key): string
    {
        return self::bind([$array, $key], static fn (string $a, string $k): string => self::bind(
            ["(select (arr_pos {$a}) {$k})"],
            static fn (string $p): string => SmtBuilder::and(
                SmtBuilder::apply('<=', '0', $p),
                SmtBuilder::apply('<', $p, self::count($a)),
                SmtBuilder::apply('=', self::keyAt($a, $p), $k),
            ),
        ));
    }

    /**
     * Returns the value of a key, meaningful where the key is present.
     *
     * @param string $array SMT array term.
     * @param string $key Key SMT term.
     * @return string Value SMT term.
     */
    public static function get(string $array, string $key): string
    {
        return self::bind([$array, $key], static fn (string $a, string $k): string => self::valueAt($a, "(select (arr_pos {$a}) {$k})"));
    }

    /**
     * Sets a key's value: in place when the key is present, otherwise appended as the last entry.
     *
     * @param string $array SMT array term.
     * @param string $key Key SMT term.
     * @param string $value Value SMT term.
     * @param string $valueSort SMT sort of the values.
     * @return string SMT array term.
     */
    public static function put(string $array, string $key, string $value, string $valueSort): string
    {
        return self::bind([$array, $key, $value], static fn (string $a, string $k, string $v): string => SmtBuilder::apply(
            'ite',
            self::has($a, $k),
            self::make($valueSort, "(arr_keys {$a})", "(store (arr_values {$a}) (select (arr_pos {$a}) {$k}) {$v})", "(arr_pos {$a})", self::count($a), "(arr_next {$a})"),
            self::insert($a, $k, $v, $valueSort),
        ));
    }

    /**
     * Appends an entry for a key known to be absent.
     *
     * @param string $array SMT array term.
     * @param string $key Absent key SMT term.
     * @param string $value Value SMT term.
     * @param string $valueSort SMT sort of the values.
     * @return string SMT array term.
     */
    public static function insert(string $array, string $key, string $value, string $valueSort): string
    {
        return self::bind([$array, $key, $value], static fn (string $a, string $k, string $v): string => self::make(
            $valueSort,
            "(store (arr_keys {$a}) (arr_count {$a}) {$k})",
            "(store (arr_values {$a}) (arr_count {$a}) {$v})",
            "(store (arr_pos {$a}) {$k} (arr_count {$a}))",
            SmtBuilder::apply('+', self::count($a), '1'),
            SmtBuilder::apply(
                'ite',
                SmtBuilder::and(self::isIntKey($k), SmtBuilder::apply('>=', "(key_int {$k})", "(arr_next {$a})")),
                SmtBuilder::apply('ite', SmtBuilder::apply('<', "(key_int {$k})", SmtBuilder::integer(self::MAX)), SmtBuilder::apply('+', "(key_int {$k})", '1'), SmtBuilder::integer(self::MAX)),
                "(arr_next {$a})",
            ),
        ));
    }

    /**
     * Returns the key `$array[] = ...` uses: the next free element, or 0 before any int key.
     *
     * @param string $array SMT array term.
     * @return string Key SMT term.
     */
    public static function appendKey(string $array): string
    {
        return self::intKey(self::appendInteger($array));
    }

    /**
     * Returns the stored next key: the one PHP would append with, or `PHP_INT_MIN` before the first integer key.
     *
     * @param string $array SMT array term.
     * @return string SMT integer term.
     */
    public static function next(string $array): string
    {
        return "(arr_next {$array})";
    }

    /**
     * Returns the int `$array[] = ...` uses as its key: the next free element, or 0 before any int key.
     *
     * @param string $array SMT array term.
     * @return string Integer SMT term.
     */
    public static function appendInteger(string $array): string
    {
        return self::bind([$array], static fn (string $a): string => SmtBuilder::apply(
            'ite',
            SmtBuilder::apply('=', "(arr_next {$a})", SmtBuilder::integer(self::MIN)),
            '0',
            "(arr_next {$a})",
        ));
    }

    /**
     * Removes a key's entry if present, shifting later entries down; the next free element is kept.
     *
     * @param string $array SMT array term.
     * @param string $key Key SMT term.
     * @param string $valueSort SMT sort of the values.
     * @return string SMT array term.
     */
    public static function delete(string $array, string $key, string $valueSort): string
    {
        return self::bind([$array, $key], static fn (string $a, string $k): string => self::bind(
            ["(select (arr_pos {$a}) {$k})"],
            static function (string $p) use ($a, $k, $valueSort): string {
                $i = SmtBuilder::unusedName('i!', [$a, $k, $p]);
                $j = SmtBuilder::unusedName('j!', [$a, $k, $p]);
                $q = "(select (arr_pos {$a}) {$j})";
                $shifted = static fn (string $field): string => "(lambda (({$i} Int)) (ite (< {$i} {$p}) (select ({$field} {$a}) {$i}) (select ({$field} {$a}) (+ {$i} 1))))";

                return SmtBuilder::apply('ite', self::has($a, $k), self::make(
                    $valueSort,
                    $shifted('arr_keys'),
                    $shifted('arr_values'),
                    "(lambda (({$j} Key)) (ite (= {$j} {$k}) (- 1) (ite (> {$q} {$p}) (- {$q} 1) {$q})))",
                    SmtBuilder::apply('-', self::count($a), '1'),
                    "(arr_next {$a})",
                ), $a);
            },
        ));
    }

    /**
     * Builds the condition that an array is a list: its keys are 0, 1, ... in order, as array_is_list() tests.
     *
     * @param string $array SMT array term.
     * @return string Boolean SMT term.
     */
    public static function isList(string $array): string
    {
        return self::forAllPositions($array, static fn (string $a, string $i): string => SmtBuilder::apply('=', self::keyAt($a, $i), self::intKey($i)), self::isSymbol($array));
    }

    /**
     * Builds the condition that every key is an int, or that every key is a string.
     *
     * @param string $array SMT array term.
     * @param bool $integers True for int keys, false for string keys.
     * @return string Boolean SMT term.
     */
    public static function keysAre(string $array, bool $integers): string
    {
        $constructor = $integers ? 'ikey' : 'skey';

        return self::forAllPositions($array, static fn (string $a, string $i): string => "((_ is {$constructor}) " . self::keyAt($a, $i) . ')', self::isSymbol($array));
    }

    /**
     * Builds the constraint every array value satisfies: entries indexed by their positions, values in their
     * domain and int keys below the next free element.
     *
     * @param string $array SMT array term.
     * @param \Closure(string): string $valueDomain Domain of one value term.
     * @return string Boolean SMT term.
     */
    public static function wellFormed(string $array, \Closure $valueDomain): string
    {
        return self::bind([$array], static fn (string $a): string => SmtBuilder::and(
            SmtBuilder::apply('<=', '0', self::count($a)),
            SmtBuilder::apply('<=', self::count($a), SmtBuilder::integer(self::MAX)),
            SmtBuilder::apply('<=', SmtBuilder::integer(self::MIN), "(arr_next {$a})"),
            SmtBuilder::apply('<=', "(arr_next {$a})", SmtBuilder::integer(self::MAX)),
            self::forAllPositions($a, static fn (string $array, string $i): string => self::bind(
                [self::keyAt($array, $i)],
                static fn (string $k): string => SmtBuilder::and(
                    SmtBuilder::apply('=', "(select (arr_pos {$array}) {$k})", $i),
                    $valueDomain(self::valueAt($array, $i)),
                    SmtBuilder::implies(
                        self::isIntKey($k),
                        SmtBuilder::or(SmtBuilder::apply('<', "(key_int {$k})", "(arr_next {$array})"), SmtBuilder::apply('=', "(arr_next {$array})", SmtBuilder::integer(self::MAX))),
                    ),
                ),
            ), self::isSymbol($array)),
        ));
    }

    /**
     * Builds PHP's identity of two arrays: the same keys in the same order with identical values.
     *
     * @param string $left SMT array term.
     * @param string $right SMT array term.
     * @param \Closure(string, string): string $valueIdentity Identity of two value terms.
     * @return string Boolean SMT term.
     */
    public static function identical(string $left, string $right, \Closure $valueIdentity): string
    {
        return self::bind([$left, $right], static fn (string $l, string $r): string => SmtBuilder::and(
            SmtBuilder::apply('=', self::count($l), self::count($r)),
            self::forAllPositions($l, static fn (string $a, string $i): string => SmtBuilder::and(
                SmtBuilder::apply('=', self::keyAt($a, $i), self::keyAt($r, $i)),
                $valueIdentity(self::valueAt($a, $i), self::valueAt($r, $i)),
            ), self::isSymbol($left) && self::isSymbol($right), [$r]),
        ));
    }

    /**
     * Builds the int key of an integer.
     *
     * @param string $integer Integer SMT term.
     * @return string Key SMT term.
     */
    public static function intKey(string $integer): string
    {
        return "(ikey {$integer})";
    }

    /**
     * Builds the key of a string that PHP does not convert to an integer key.
     *
     * @param string $string SMT string term.
     * @return string SMT term of sort Key.
     */
    public static function plainStringKey(string $string): string
    {
        return "(skey {$string})";
    }

    /**
     * Builds the condition that a key is an int key.
     *
     * @param string $key Key SMT term.
     * @return string Boolean SMT term.
     */
    public static function isIntKey(string $key): string
    {
        return "((_ is ikey) {$key})";
    }

    /**
     * Builds the key of a string as PHP converts it: a canonical decimal int within the int range becomes an int
     * key, any other string, including "-0", "01" and "+1", stays a string key.
     *
     * @param string $string SMT string term.
     * @return string Key SMT term.
     */
    public static function stringKey(string $string): string
    {
        return self::bind([$string], static function (string $s): string {
            $negative = SmtBuilder::apply('str.prefixof', SmtBuilder::string('-'), $s);
            $magnitude = SmtBuilder::apply('ite', $negative, SmtBuilder::apply('str.to_int', SmtBuilder::apply('str.substr', $s, '1', SmtBuilder::apply('-', SmtBuilder::apply('str.len', $s), '1'))), SmtBuilder::apply('str.to_int', $s));

            return self::bind([SmtBuilder::apply('ite', $negative, SmtBuilder::apply('-', $magnitude), $magnitude)], static fn (string $value): string => SmtBuilder::apply(
                'ite',
                SmtBuilder::and(
                    SmtBuilder::apply('str.in_re', $s, '(re.union (str.to_re "0") (re.++ (re.opt (str.to_re "-")) (re.range "1" "9") (re.* (re.range "0" "9"))))'),
                    SmtBuilder::apply('<=', SmtBuilder::integer(self::MIN), $value),
                    SmtBuilder::apply('<=', $value, SmtBuilder::integer(self::MAX)),
                ),
                self::intKey($value),
                self::plainStringKey($s),
            ));
        });
    }

    /**
     * Binds compound terms to fresh names, so a body can use each several times without repeating it.
     *
     * @param list<string> $terms Terms to bind; symbols and literals are used as they are.
     * @param \Closure(string...): string $body Body over the bound names, in the order of the terms.
     * @return string SMT term.
     */
    public static function bind(array $terms, \Closure $body): string
    {
        $names = [];
        $bindings = [];
        foreach ($terms as $term) {
            $atomic = self::isSymbol($term);
            $name = $atomic ? $term : SmtBuilder::unusedName('b!', [...$terms, ...$names]);
            $names[] = $name;
            if (!$atomic) {
                $bindings[$name] = $term;
            }
        }

        $result = $body(...$names);
        foreach (array_reverse($bindings, true) as $name => $term) {
            $result = SmtBuilder::let($name, $term, $result);
        }

        return $result;
    }

    /**
     * Builds a condition for every position below the count, instantiated through the entries it reads.
     *
     * Patterns may only mention symbols, so a quantifier over a compound array, such as a literal, leaves the
     * choice of patterns to the solver.
     *
     * @param string $array SMT array term.
     * @param \Closure(string, string): string $condition Condition over the bound array and position.
     * @param bool $symbol Whether the array, before any let binding, is a solver constant, so it may appear in patterns.
     * @param list<string> $context Other terms the condition mentions, so the position symbol captures none of them.
     * @return string Boolean SMT term.
     */
    private static function forAllPositions(string $array, \Closure $condition, bool $symbol, array $context = []): string
    {
        return self::bind([$array], static function (string $a) use ($condition, $context, $symbol): string {
            $i = SmtBuilder::unusedName('i!', [$a, ...$context]);
            $body = '(=> (and (<= 0 ' . $i . ') (< ' . $i . ' ' . self::count($a) . ')) ' . $condition($a, $i) . ')';

            return $symbol
                ? "(forall (({$i} Int)) (! {$body} :pattern ((select (arr_keys {$a}) {$i})) :pattern ((select (arr_values {$a}) {$i}))))"
                : "(forall (({$i} Int)) {$body})";
        });
    }

    /**
     * Tells whether a term is a solver constant or literal rather than a compound term.
     *
     * @param string $term SMT term.
     * @return bool True for symbols.
     */
    private static function isSymbol(string $term): bool
    {
        return preg_match('/^[^\s()"]+$/', $term) === 1;
    }

    /**
     * Builds an array from its fields.
     *
     * @param string $valueSort SMT sort of the values.
     * @param string ...$fields Keys, values, positions, count and next free element.
     * @return string SMT term.
     */
    private static function make(string $valueSort, string ...$fields): string
    {
        return SmtBuilder::apply('(as mk_array ' . self::sort($valueSort) . ')', ...$fields);
    }

    /**
     * Builds a values field for an array without entries, from a value of the sort that is never read.
     *
     * @param string $valueSort SMT sort of the values.
     * @return string SMT array term.
     */
    private static function noValues(string $valueSort): string
    {
        $unread = SmtBuilder::nonNull(SmtBuilder::null(SmtBuilder::nullableSort($valueSort)));

        return "((as const (Array Int {$valueSort})) {$unread})";
    }
}
