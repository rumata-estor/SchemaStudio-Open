<?php

// SchemaStudio: protect internal PHP files from direct HTTP access.
if (PHP_SAPI !== 'cli' && (
    !defined('MODX_CORE_PATH') ||
    (isset($_SERVER['SCRIPT_FILENAME']) &&
     realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__)
)) {
    http_response_code(403);
    exit;
}


class SchemaStudioResourceHelper
{
    /** @var modX */
    protected $modx;
    private $managerPreview;

    public function __construct(SchemaStudioModxBase $modx, bool $managerPreview = false)
    {
        $this->modx = $modx;
        $this->managerPreview = $managerPreview;
    }

    public function getResource($id)
    {
        return $this->modx->getObject(SchemaStudioModxCompat::model('modResource'), array('id' => (int)$id, 'deleted' => 0));
    }

    public function makeUrl($resourceId)
    {
        return $this->modx->makeUrl((int)$resourceId, '', '', 'full');
    }

    public function siteUrl()
    {
        $url = $this->modx->getOption('site_url');
        return rtrim($url, '/') . '/';
    }

    /** Public eligibility is independent of manager sudo privileges. */
    public function isPublic($resource, $context = null)
    {
        if (!($resource instanceof SchemaStudioResourceBase)
            || (int)$resource->get('id') <= 0 || $resource->get('deleted')
            || !$resource->get('published')) return false;
        $key = (string)$resource->get('context_key');
        if ($key === '' || $key === 'mgr' || ($context !== null && $key !== $context)) return false;
        if (!SchemaStudioModxCompat::is3() && $resource->get('privateweb')) return false;
        try {
            if (!$resource->checkPolicy('load') || !$resource->checkPolicy('view')) return false;
            $ctx = $this->modx->getContext($key);
            if (!$ctx || !$ctx->checkPolicy('load')) return false;
            return $this->anonymousAllows($ctx, $key, 'load')
                && $this->anonymousAllows($resource, $key, 'load')
                && $this->anonymousAllows($resource, $key, 'view');
        } catch (\Throwable $e) { return false; }
    }

    private $anonymousAcl = array();
    private function anonymousAllows($object, $context, $permission)
    {
        $m = $this->modx;
        $policy = $m->getTableName(SchemaStudioModxCompat::model('modAccessPolicy'));
        if ($object instanceof SchemaStudioResourceBase) {
            $access = $m->getTableName(SchemaStudioModxCompat::model('modAccessResourceGroup'));
            $membership = $m->getTableName(SchemaStudioModxCompat::model('modResourceGroupResource'));
            $sql = "SELECT A.principal_class,A.principal,A.authority,P.data FROM {$access} A
                JOIN {$membership} R ON R.document_group=A.target
                LEFT JOIN {$policy} P ON P.id=A.policy
                WHERE R.document=:target
                AND (A.context_key=:context OR A.context_key IS NULL OR A.context_key='')";
            $params = array(':target'=>(int)$object->get('id'), ':context'=>$context);
        } else {
            $access = $m->getTableName(SchemaStudioModxCompat::model('modAccessContext'));
            $sql = "SELECT A.principal_class,A.principal,A.authority,P.data FROM {$access} A
                LEFT JOIN {$policy} P ON P.id=A.policy WHERE A.target=:target";
            $params = array(':target'=>$context);
        }
        $cacheKey = $context . ':' . ($object instanceof SchemaStudioResourceBase ? (int)$object->get('id') : 'context');
        if (!array_key_exists($cacheKey, $this->anonymousAcl)) {
            $rows = $this->readAclRows($sql, $params);
            if ($rows === null) return false;
            $this->anonymousAcl[$cacheKey] = $rows;
        }
        $rows = $this->anonymousAcl[$cacheKey];
        if (!$rows) return true;
        foreach ($rows as $grant) {
            if (!in_array($grant['principal_class'], array('modUserGroup', 'MODX\\Revolution\\modUserGroup'), true)) return false;
        }
        foreach ($rows as $grant) {
            if ((string)$grant['principal'] !== '0'
                || !is_numeric($grant['authority']) || (int)$grant['authority'] < 0
                || !is_string($grant['data'])) continue;
            $data = json_decode($grant['data'], true);
            if (is_array($data) && isset($data[$permission])
                && in_array($data[$permission], array(true, 1, '1'), true)) return true;
        }
        return false;
    }

    private function readAclRows($sql, array $params): ?array
    {
        $stmt = $this->modx->prepare($sql);
        if (!$stmt || !$stmt->execute($params)) return null;
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        return is_array($rows) && $stmt->errorCode() === '00000' ? $rows : null;
    }

    private $anonymousTvAcl = array();
    private $tvAclOptions = array();

    private function publicTvAllows($tvId, $category, $context): bool
    {
        if (!(is_int($category) || is_string($category)) || !ctype_digit((string)$category)
            || !is_string($context) || $context === '' || $context === 'mgr') return false;
        $category = (int)$category;
        $key = $context.':'.$tvId.':'.$category;
        if (!array_key_exists($key, $this->anonymousTvAcl)) {
            $this->anonymousTvAcl[$key] = $this->readPublicTvAccess($tvId, $category, $context);
        }
        return $this->anonymousTvAcl[$key];
    }

    private function readPublicTvAccess($tvId, $category, $context): bool
    {
        // Native TV policy has two sources, TV resource groups and category ancestors.
        // Read both directly because loading native user attributes can change the session.
        $m = $this->modx;
        $policy = $m->getTableName(SchemaStudioModxCompat::model('modAccessPolicy'));
        $groupAccess = $m->getTableName(SchemaStudioModxCompat::model('modAccessResourceGroup'));
        $tvGroups = $m->getTableName(SchemaStudioModxCompat::model('modTemplateVarResourceGroup'));
        $groupRows = $this->readAclRows(
            "SELECT A.principal_class,A.principal,A.authority,P.data FROM {$groupAccess} A
             JOIN {$tvGroups} T ON T.documentgroup=A.target
             LEFT JOIN {$policy} P ON P.id=A.policy
             WHERE T.tmplvarid=:tv AND (A.context_key=:context OR A.context_key IS NULL OR A.context_key='')",
            array(':tv'=>$tvId, ':context'=>$context)
        );
        if ($groupRows === null) return false;

        $categoryAccess = $m->getTableName(SchemaStudioModxCompat::model('modAccessCategory'));
        $closure = $m->getTableName(SchemaStudioModxCompat::model('modCategoryClosure'));
        $categoryRows = $this->readAclRows(
            "SELECT C.ancestor,A.id AS acl_id,A.principal_class,A.principal,A.authority,P.data FROM {$closure} C
             LEFT JOIN {$categoryAccess} A ON A.target=C.ancestor
                 AND (A.context_key=:context OR A.context_key IS NULL OR A.context_key='')
             LEFT JOIN {$policy} P ON P.id=A.policy WHERE C.descendant=:category",
            array(':category'=>$category, ':context'=>$context)
        );
        if ($categoryRows === null) return false;
        $hasCategory = $category === 0;
        $categoryGrants = array();
        foreach ($categoryRows as $row) {
            if (!isset($row['ancestor']) || !array_key_exists('acl_id', $row)) return false;
            if ((int)$row['ancestor'] === $category) $hasCategory = true;
            if ($row['acl_id'] !== null) $categoryGrants[] = $row;
        }
        if (!$hasCategory) return false;
        if (!$groupRows && !$categoryGrants) return true;

        $options = $this->publicTvAclOptions($context);
        if ($options === null) return false;
        $grants = array_merge(
            $options['access_resource_group_enabled'] ? $groupRows : array(),
            $options['access_category_enabled'] ? $categoryGrants : array()
        );
        if (!$grants) return true;

        $principalClass = SchemaStudioModxCompat::model('modUserGroup');
        $allowed = false;
        foreach ($grants as $row) {
            if (($row['principal_class'] ?? null) !== $principalClass
                || !ctype_digit((string)($row['principal'] ?? ''))
                || !ctype_digit((string)($row['authority'] ?? ''))) return false;
            if ((string)$row['principal'] !== '0') continue;
            $data = is_string($row['data'] ?? null) ? json_decode($row['data'], true) : null;
            if (!is_array($data)) return false;
            if (in_array($data['view'] ?? null, array(true, 1, '1'), true)) $allowed = true;
        }
        return $allowed;
    }

    private function publicTvAclOptions($context): ?array
    {
        if (array_key_exists($context, $this->tvAclOptions)) return $this->tvAclOptions[$context];
        // Use persisted settings for the resource context, without current-user overrides.
        $system = $this->modx->getTableName(SchemaStudioModxCompat::model('modSystemSetting'));
        $contextSettings = $this->modx->getTableName(SchemaStudioModxCompat::model('modContextSetting'));
        $keys = "('access_resource_group_enabled','access_category_enabled')";
        $rows = $this->readAclRows(
            "SELECT S.`key`,S.value,0 AS scoped FROM {$system} S WHERE S.`key` IN {$keys}
             UNION ALL SELECT C.`key`,C.value,1 AS scoped FROM {$contextSettings} C
             WHERE C.context_key=:context AND C.`key` IN {$keys}",
            array(':context'=>$context)
        );
        if ($rows === null) return null;
        $options = array('access_resource_group_enabled'=>true, 'access_category_enabled'=>true);
        $overrides = array();
        foreach ($rows as $row) {
            $key = $row['key'] ?? '';
            $scope = (string)($row['scoped'] ?? '');
            $value = $row['value'] ?? null;
            if (!array_key_exists($key, $options) || !in_array($scope, array('0','1'), true)
                || !in_array($value, array('', '0', '1', 0, 1, false, true), true)) return null;
            if ($scope === '1') $overrides[$key] = (bool)$value;
            else $options[$key] = (bool)$value;
        }
        return $this->tvAclOptions[$context] = $overrides + $options;
    }

    public function normalizeUrl($url)
    {
        if (!is_scalar($url) || strlen((string)$url) > 10000) return '';
        $url = trim((string)$url);
        if ($url === '') return '';
        if (preg_match('~<img[^>]+src=["\']([^"\']+)["\']~i', $url, $m)) $url = $m[1];
        $url = html_entity_decode($url, ENT_QUOTES, 'UTF-8');
        if (preg_match('~^[a-z][a-z0-9+.-]*:~i', $url) && !preg_match('~^https?://~i', $url)) return '';
        if (strpos($url, '//') === 0) $url = 'https:' . $url;
        elseif (!preg_match('~^https?://~i', $url)) $url = rtrim($this->siteUrl(), '/') . '/' . ltrim($url, '/');
        return SchemaStudioGlobalGraph::url($url) ?? '';
    }

    /** Read literal TV data only, never render a TV or evaluate a MODX binding.
     * A TV must be assigned to this resource's actual template and accessible.
     */
    private $tvDefinitions = array();
    private $tvAssignments = array();
    public function tvValue(SchemaStudioResourceBase $resource, $name)
    {
        if (!is_string($name) || !preg_match('/^[a-zA-Z0-9_.-]{1,100}$/D', $name)) return null;
        try {
            return $this->readTvValue($resource, $name);
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function readTvValue(SchemaStudioResourceBase $resource, $name)
    {
        if (!array_key_exists($name, $this->tvDefinitions)) {
            $this->tvDefinitions[$name] = $this->modx->getObject(SchemaStudioModxCompat::model('modTemplateVar'), array('name'=>$name));
        }
        $tv = $this->tvDefinitions[$name];
        if (!$tv) return null;
        $tvId = (int)$tv->get('id');
        $template = (int)$resource->get('template');
        if ($tvId <= 0 || $template <= 0) return null;
        if ($this->managerPreview ? !$tv->checkPolicy('view')
            : !$this->publicTvAllows($tvId, $tv->get('category'), $resource->get('context_key'))) return null;
        $key = $template . ':' . $tvId;
        if (!array_key_exists($key, $this->tvAssignments)) {
            $this->tvAssignments[$key] = (bool)$this->modx->getObject(SchemaStudioModxCompat::model('modTemplateVarTemplate'), array('tmplvarid'=>$tvId,'templateid'=>$template));
        }
        if (!$this->tvAssignments[$key]) return null;
        $row = $this->modx->getObject(SchemaStudioModxCompat::model('modTemplateVarResource'), array('tmplvarid'=>$tvId,'contentid'=>(int)$resource->get('id')));
        $raw = $row ? $row->get('value') : $tv->get('default_text');
        if (!is_scalar($raw) || strlen((string)$raw) > self::MAX_FAQ_BYTES) return null;
        $raw = (string)$raw;
        // Do not publish dynamic instructions or attempt to resolve them.
        if (preg_match('//u', $raw)!==1 || preg_match('/^\s*@[a-z]/i', $raw) || strpos($raw, '[[')!==false) return null;
        return $raw;
    }

    public function fieldValue(SchemaStudioResourceBase $resource, $fieldList, $fallback = '')
    {
        $fields = is_array($fieldList) ? $fieldList : explode(',', substr((string)$fieldList, 0, 4000));
        $fields = array_slice($fields, 0, 20);
        foreach ($fields as $field) {
            if (!is_string($field)) continue;
            $field = trim($field);
            if ($field === '') {
                continue;
            }
            $value = '';
            if (strpos($field, 'tv:') === 0) {
                $tvName = substr($field, 3);
                if (!preg_match('/^[a-zA-Z0-9_.-]{1,100}$/D', $tvName)) continue;
                $value = $this->tvValue($resource, $tvName);
            } else {
                if (!in_array($field, SchemaStudioTemplateConfig::fields(), true)) continue;
                $value = $resource->get($field);
            }
            $value = $this->cleanText($value);
            if ($value !== '') {
                return $value;
            }
        }
        return $this->cleanText($fallback);
    }

    public function cleanText($value)
    {
        if (!is_scalar($value) || strlen((string)$value) > 65536 || preg_match('//u', (string)$value) !== 1) return '';
        // Mark block boundaries before stripping tags. Leave attributes (including quoted >) to strip_tags.
        $value = preg_replace(
            '~</?(?:br|hr|p|div|h[1-6]|ul|ol|li|dl|dt|dd|table|caption|thead|tbody|tfoot|tr|th|td|'
            . 'article|section|header|footer|main|aside|nav|address|blockquote|pre|figure|figcaption|'
            . 'details|summary|form|fieldset|legend)(?=[\s/>])~i',
            ' $0',
            (string)$value
        );
        $value = html_entity_decode(strip_tags($value), ENT_QUOTES, 'UTF-8');
        $value = preg_replace('/\s+/u', ' ', $value);
        return trim($value);
    }

    public function normalizePrice($value)
    {
        $value = $this->cleanText($value);
        if ($value === '') {
            return '';
        }
        $value = preg_replace('/(?:руб\.?|₽|\s)+/iu', '', $value);
        $value = str_replace(',', '.', $value);
        if (preg_match('/\d+(?:\.\d+)?/', $value, $m)) {
            return $m[0];
        }
        return '';
    }

    const MAX_CANDIDATES = 200;
    const MAX_ID_BYTES = 16384;
    const MAX_FAQ_BYTES = 262144;

    /** Query limit is applied before xPDO materializes objects. */
    public function candidateResources(array $ids, array $parents, $context, &$truncated)
    {
        $limit = self::MAX_CANDIDATES;
        $model = SchemaStudioModxCompat::model('modResource');
        $out = array();
        foreach ($ids as $id) {
            if (count($out) >= $limit) { $truncated = true; break; }
            $out[] = array($id, $this->modx->getObject($model, array('id'=>$id)));
        }
        foreach ($parents as $parent) {
            $remaining = $limit - count($out);
            if ($remaining <= 0) { $truncated = true; break; }
            $q = $this->modx->newQuery($model, array('parent'=>$parent, 'context_key'=>$context));
            $q->sortby('id','ASC');
            $q->limit($remaining + 1);
            foreach ($this->modx->getCollection($model,$q) as $item) {
                if (count($out) >= $limit) { $truncated = true; break 2; }
                $out[] = array((int)$item->get('id'),$item);
            }
        }
        return $out;
    }

    public function getResourcesByConfig(array $config, SchemaStudioResourceBase $origin, $diagnostics)
    {
        $truncated = false;
        $ids = $this->parseIds($config['ids'] ?? '', $truncated);
        $parents = $this->parseIds($config['parents'] ?? '', $truncated);
        $resources = array(); $seen = array(); $context = $origin->get('context_key');
        foreach ($this->candidateResources($ids,$parents,$context,$truncated) as $candidate) {
            list($id,$resource) = $candidate;
            if ($id === (int)$origin->get('id') || isset($seen[$id]) || !$this->isPublic($resource,$context)) continue;
            $resources[] = $resource; $seen[$id] = true;
        }
        if ($truncated) $diagnostics->warning('General','Список ограничен бюджетом 200 кандидатов; часть ресурсов не проверена.');
        return $resources;
    }

    public function parseIds($value, &$truncated = false)
    {
        if (is_array($value)) $parts = $value;
        elseif (is_scalar($value)) {
            $value = (string)$value;
            if (strlen($value) > self::MAX_ID_BYTES) { $truncated = true; return array(); }
            $parts = preg_split('/[,\s]+/', $value, -1, PREG_SPLIT_NO_EMPTY);
        } else return array();
        $ids = array(); $scanned = 0;
        foreach ($parts as $part) {
            if (++$scanned > self::MAX_CANDIDATES) { $truncated = true; break; }
            if (!is_int($part) && (!is_string($part) || !ctype_digit($part))) continue;
            $id = (int)$part;
            if ($id > 0) $ids[$id] = $id;
        }
        return array_values($ids);
    }
}
