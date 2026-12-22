<?php
$_SERVER['HTTP_HOST'] = 'localhost';
define('MODX_API_MODE', true);
require $argv[1].'/index.php';
if (!isset($modx) || !$modx->user || (int)$modx->user->get('id') !== 0) {
    throw new RuntimeException('Guest context required');
}
$base = dirname(__DIR__, 2).'/schemastudio/model/schemastudio/';
require_once $base.'schemastudio.class.php';
require_once $base.'helpers/resourcehelper.class.php';
$helper = new SchemaStudioResourceHelper($modx);
$class = SchemaStudioModxCompat::model('modResource');
$id = (int)$modx->getOption('site_start');
$page = $modx->getObject($class, $id);
if (!$page || !$helper->isPublic($page)) {
    throw new RuntimeException('Expected public start page');
}
echo "PASS guest start page\n";
foreach (['published'=>0, 'deleted'=>1] as $field=>$value) {
    $fixture = $modx->getObject($class, $id);
    $fixture->set($field, $value);
    if ($helper->isPublic($fixture)) {
        throw new RuntimeException("Unexpected visibility for $field");
    }
    echo "PASS $field=$value in memory\n";
}
echo "PASS integration\n";
