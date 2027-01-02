<?php
declare(strict_types=1);

use Automattic\BlocksEngine\PhpTransformer\Contract\BoxTree;

// Selectors in the sidecar name the same nodes even when a media query hides
// their boxes. Capture reports selector membership, not just visible nodes.
return static function (string $chrome, string $css, array $matches, bool $captured): array {
    $html = '<!doctype html><html><head><style data-node="s">' . $css . '</style></head><body>' . $chrome
        . '<main><p data-node="p">Body</p></main></body></html>';
    $html = $captured ? str_replace(' data-node=', ' data-blocks-engine-node-id=', $html) : (preg_replace('/ data-node="[^"]*"/', '', $html) ?? $html);
    $artifact = array('entrypoint' => 'index.html', 'files' => array('index.html' => $html));
    if (!$captured) return $artifact;

    preg_match_all('/data-blocks-engine-node-id="([^"]+)"/', $html, $ids);
    $observations = array_fill_keys($ids[1], array());
    foreach ($matches as [$selector, $path, $conditions, $matched]) {
        if (array() === $conditions) continue;
        foreach ($matched as $id) {
            $observations[$id]['viewports']['mobile'] = array('box' => array(0, 0, 0, 0), 'styles' => array('display' => 'none'));
        }
    }
    $sidecar = box_tree_fixture_sidecar('index.html', $html, $observations);
    $tree = json_decode($sidecar['content'], true, 512, JSON_THROW_ON_ERROR);
    $rules = $nodes = array();
    foreach ($matches as [$selector, $path, $conditions, $matched]) {
        $rules[] = array('sheet' => 0, 'path' => $path, 'conditions' => $conditions, 'selector' => $selector, 'selectors' => array(array('text' => $selector)));
        $nodes[] = array($matched);
    }
    $tree['rule_matches'] = array(
        'schema' => BoxTree::RULE_MATCHES_SCHEMA,
        'sheets' => array(array('owner' => 's', 'inline' => 0)),
        'rules' => $rules,
        'viewports' => array('desktop' => $nodes, 'mobile' => $nodes),
    );
    $artifact['files'][$sidecar['path']] = json_encode($tree, JSON_THROW_ON_ERROR);
    return $artifact;
};
