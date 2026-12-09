<?php

App::uses('AbstractMigration', 'Migration');
App::uses('AbstractGrammar', 'Migration/Grammar');
App::uses('SchemaBuilder', 'Migration');

/**
 * Give bruteforces, system_settings and attr_value_counts an auto-increment id
 */
class Migration_20260909_175232_add_id_to_keyless_tables extends AbstractMigration
{
    public $description = 'Give bruteforces, system_settings and attr_value_counts an auto-increment id';

    /**
     * True if this touches a table the session data is built from, and every
     * user therefore has to log in again.
     *
     * @var bool
     */
    public $requiresLogout = false;

    /**
     * Every MISP table has an auto-increment `id` as its primary key. These
     * three did not: bruteforces had no key at all, and system_settings and
     * attr_value_counts were keyed on the natural column they are looked up
     * by. Nothing in the application needed the id - but CakePHP asks the
     * driver for the inserted id after every save(), and while MySQL answers 0
     * for a table with no auto-increment, PostgreSQL's driver asks a sequence
     * by name and errors when there is none. The datasource now tolerates
     * that; this removes the exception.
     *
     * For the two natural keys the order matters: the unique index over the
     * old key column comes first, so the column is never unconstrained, then
     * the primary key constraint goes, then the id arrives carrying the new
     * one. system_settings keeps `setting` as the *model's* primary key, and
     * the upsert Correlation::generateTopOnDemand() runs infers its conflict
     * target from the unique index, so both keep working as they did.
     *
     * Each table is guarded: a re-run after a partial failure declares only
     * what is still missing.
     *
     * On MySQL each table is changed by a single ALTER. With
     * sql_generate_invisible_primary_key (default on Azure Database for MySQL
     * and allowed on MySQL >= 8.0.30) or sql_require_primary_key, a table must
     * keep a primary key at every step, so DROP PRIMARY KEY on its own is
     * rejected (1235/3750), and a keyless table already carries an invisible
     * auto-increment `my_row_id` primary key that a second AUTO_INCREMENT
     * column cannot sit next to (1075/1068). Dropping the old key (and
     * `my_row_id`) and adding `id` in one statement satisfies both.
     *
     * @param SchemaBuilder $schema
     * @return void
     */
    public function up(SchemaBuilder $schema)
    {
        $inspector = $this->inspector();
        $tables = array(
            'bruteforces' => null,
            'system_settings' => 'setting',
            'attr_value_counts' => 'value',
        );
        foreach ($tables as $table => $naturalKey) {
            if (!$inspector->hasTable($table) || $inspector->hasColumn($table, 'id')) {
                continue;
            }
            $primaryKey = $inspector->primaryKey($table);
            $invisibleKey = $primaryKey === array('my_row_id') || $inspector->hasColumn($table, 'my_row_id');
            $byFlavour = array();
            foreach (AbstractGrammar::flavours() as $flavour) {
                $builder = new SchemaBuilder(AbstractGrammar::offline($flavour));
                $t = $builder->table($table);
                if ($naturalKey !== null && !$inspector->hasIndex($table, $naturalKey, true, false)) {
                    $t->addIndex($naturalKey, array('unique' => true));
                }
                if ($flavour === AbstractGrammar::FLAVOUR_MYSQL && $invisibleKey) {
                    $t->dropPrimaryKey();
                    $t->dropColumn('my_row_id');
                } elseif ($naturalKey !== null && $primaryKey !== array()) {
                    $t->dropPrimaryKey();
                }
                $t->addColumn('id', 'primary_key', array('first' => true));
                $statements = $builder->toSql();
                $byFlavour[$flavour] = $flavour === AbstractGrammar::FLAVOUR_MYSQL
                    ? $this->singleAlter($statements)
                    : $statements;
            }
            $schema->rawSql($byFlavour);
        }
    }

    /**
     * Fold "ALTER TABLE `t` <spec>;" statements for one table into a single
     * "ALTER TABLE `t` <spec>, <spec>, ...;".
     *
     * @param array $statements
     * @return string
     */
    private function singleAlter(array $statements)
    {
        $prefix = null;
        $specs = array();
        foreach ($statements as $statement) {
            if (!preg_match('/^(ALTER TABLE\s+\S+)\s+(.*?);?\s*$/s', $statement, $matches)) {
                throw new RuntimeException(sprintf('Cannot combine statement: %s', $statement));
            }
            if ($prefix !== null && $prefix !== $matches[1]) {
                throw new RuntimeException('Cannot combine statements for different tables.');
            }
            $prefix = $matches[1];
            $specs[] = $matches[2];
        }
        return $prefix . ' ' . implode(', ', $specs) . ';';
    }
}
