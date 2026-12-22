<?php
/**
 * @author CONTENT CONTROL https://contentcontrol.berlin/
 * @copyright CONTENT CONTROL https://contentcontrol.berlin/
 * @license https://www.gnu.org/licenses/gpl.html GNU General Public License
 */

namespace midgard\portable\storage\dql;

use midgard\portable\api\error\exception;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\DBAL\Platforms\MySQL80Platform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SqlitePlatform;
use Doctrine\ORM\Query\AST\Functions\FunctionNode;
use Doctrine\ORM\Query\AST\Node;
use Doctrine\ORM\Query\AST\PathExpression;
use Doctrine\ORM\Query\Parser;
use Doctrine\ORM\Query\QueryException;
use Doctrine\ORM\Query\SqlWalker;
use Doctrine\ORM\Query\TokenType;

/**
 * DQL function for tree constraints: INTREE(c.up, :ids) = 1
 *
 * Matches when the link points to one of the given ids or to any of their descendants
 * (following the target type's upfield). The descendants are collected with a recursive CTE
 * in a subquery, so the whole constraint runs as part of the query. Enabled SQL filters
 * (softdelete) apply to the descendants, like they would in DQL.
 *
 * DQL functions can't be used as conditions on their own, so the generated SQL ends in "AND 1"
 * to absorb the comparison: always write it as INTREE(...) = 1
 */
class intree extends FunctionNode
{
    private PathExpression $path;

    private Node $ids;

    private static function is_supported(AbstractPlatform $platform) : bool
    {
        return $platform instanceof SqlitePlatform
            || $platform instanceof MySQL80Platform
            || $platform instanceof MariaDBPlatform
            || $platform instanceof PostgreSQLPlatform;
    }

    public function parse(Parser $parser) : void
    {
        $parser->match(TokenType::T_IDENTIFIER);
        $parser->match(TokenType::T_OPEN_PARENTHESIS);
        $this->path = $parser->SingleValuedAssociationPathExpression();
        $parser->match(TokenType::T_COMMA);
        $this->ids = $parser->ArithmeticPrimary();
        $parser->match(TokenType::T_CLOSE_PARENTHESIS);
    }

    public function getSql(SqlWalker $sqlWalker) : string
    {
        $em = $sqlWalker->getEntityManager();
        $platform = $sqlWalker->getConnection()->getDatabasePlatform();
        if (!self::is_supported($platform)) {
            throw new QueryException('INTREE needs a database with recursive CTE support');
        }

        $source_cm = $sqlWalker->getQueryComponent($this->path->identificationVariable)['metadata'];
        $cm = $em->getClassMetadata($source_cm->getAssociationTargetClass($this->path->field));
        $upfield = $cm->midgard['upfield'] ?? null;
        if (empty($upfield) || !$cm->hasAssociation($upfield)) {
            throw new exception('INTREE requires a link to a type with an up field');
        }

        $quoting = $em->getConfiguration()->getQuoteStrategy();
        $alias = $sqlWalker->getSQLTableAlias($cm->getTableName(), 'intree' . spl_object_id($this));

        $table = $quoting->getTableName($cm, $platform) . ' ' . $alias;
        $tree = $alias . 'tree';
        $seed = $alias . 'seed';
        $id = $alias . '.' . $quoting->getColumnName($cm->getSingleIdentifierFieldName(), $cm, $platform);
        $up = $alias . '.' . $quoting->getJoinColumnName($cm->getAssociationMapping($upfield)['joinColumns'][0], $cm, $platform);
        $filters = '';
        foreach ($em->getFilters()->getEnabledFilters() as $filter) {
            if ($constraint = $filter->addFilterConstraint($cm, $alias)) {
                $filters .= ' AND (' . $constraint . ')';
            }
        }

        // MySQL/MariaDB plan the recursive step once, from the anchor's row estimate. With many
        // start ids, they would scan the whole table on every level instead of following the up
        // index from the rows found so far, so the join order is fixed there
        if ($platform instanceof AbstractMySQLPlatform) {
            $step = $tree . ' STRAIGHT_JOIN ' . $table;
        } else {
            $step = $table . ' JOIN ' . $tree;
        }

        $link = $sqlWalker->walkPathExpression($this->path);
        // The given ids always match, even when they are deleted, so the recursion starts from them
        // without filters. Taking them from the table (rather than adding them with OR outside)
        // keeps the IN a single subquery, which MySQL/MariaDB can run as an index-driven semi-join.
        // The up values cover ids that no longer exist but are still linked to.
        // PostgreSQL allows only one non-recursive term, so both are wrapped in a derived table
        return <<<SQL
            {$link} IN (
                WITH RECURSIVE {$tree} (id) AS (
                    SELECT {$seed}.id FROM (
                        SELECT {$id} AS id FROM {$table} WHERE {$id} IN ({$this->ids->dispatch($sqlWalker)})
                        UNION
                        SELECT {$up} FROM {$table} WHERE {$up} IN ({$this->ids->dispatch($sqlWalker)})
                    ) {$seed}
                    UNION
                    SELECT {$id} FROM {$step} ON {$up} = {$tree}.id WHERE 1 = 1{$filters}
                )
                SELECT id FROM {$tree}
            ) AND 1
            SQL;
    }
}
