<?php

/*
Graph showing history of a journal (succession and parts), as GraphViz DOT.

Walks the Wikidata graph breadth-first, one SPARQL query per level (all frontier
nodes batched together), then one query for labels and dates. Results are cached
on disk because WDQS is slow and rate-limited; a stale cache entry is served if
Wikidata cannot be reached.
*/

// Warnings must never end up in the DOT output, it breaks Viz.js
ini_set('display_errors', 0);
error_reporting(E_ALL);
set_time_limit(90);

require_once(dirname(__FILE__) . '/config.inc.php');

define('HISTORY_CACHE_DIR', dirname(__FILE__) . '/cache/history');
define('HISTORY_CACHE_TTL', 7 * 24 * 60 * 60);
define('HISTORY_MAX_NODES', 150);
define('HISTORY_MAX_DEPTH', 12);

// edge type for each property, and whether the Wikidata statement points
// backwards in time (so we flip it to always draw old -> new, whole -> part)
$history_properties = array(
	'P1366' => array('type' => 'succession', 'flip' => false), // replaced by
	'P156'  => array('type' => 'succession', 'flip' => false), // followed by
	'P1365' => array('type' => 'succession', 'flip' => true),  // replaces
	'P155'  => array('type' => 'succession', 'flip' => true),  // follows
	'P527'  => array('type' => 'part',       'flip' => false), // has part(s)
);

//----------------------------------------------------------------------------------------
function fail($message)
{
	http_response_code(503);
	header('Content-type: text/plain; charset=utf-8');
	echo $message;
	exit();
}

//----------------------------------------------------------------------------------------
function sparql($query)
{
	global $config;

	$endpoint = isset($config['sparql_endpoint'])
		? $config['sparql_endpoint']
		: 'https://query.wikidata.org/sparql';

	$ch = curl_init();
	curl_setopt_array($ch, array(
		CURLOPT_URL            => $endpoint,
		CURLOPT_POST           => true,
		CURLOPT_POSTFIELDS     => http_build_query(array('query' => $query)),
		CURLOPT_RETURNTRANSFER => true,
		CURLOPT_CONNECTTIMEOUT => 10,
		CURLOPT_TIMEOUT        => 30,
		CURLOPT_HTTPHEADER     => array(
			'Accept: application/sparql-results+json',
			// WDQS asks for a descriptive User-Agent, and throttles generic ones harder
			'User-Agent: ALEC/1.0 (Wikidata journal browser; periodical history graph)',
		),
	));

	$response  = curl_exec($ch);
	$http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
	$error     = curl_error($ch);
	curl_close($ch);

	if ($response === false)
	{
		throw new Exception('Wikidata query failed: ' . $error);
	}
	if ($http_code == 429)
	{
		throw new Exception('Wikidata query service is rate-limiting requests (HTTP 429), try again later');
	}
	if ($http_code != 200)
	{
		throw new Exception('Wikidata query service returned HTTP ' . $http_code);
	}

	$obj = json_decode($response);
	if (!$obj || !isset($obj->results->bindings))
	{
		throw new Exception('Could not parse response from Wikidata');
	}

	return $obj->results->bindings;
}

//----------------------------------------------------------------------------------------
function qid($uri)
{
	return preg_replace('/^.*\//', '', $uri);
}

//----------------------------------------------------------------------------------------
function values($qids)
{
	return 'wd:' . join(' wd:', $qids);
}

//----------------------------------------------------------------------------------------
// Breadth-first walk over succession/part statements in both directions
function get_edges($id)
{
	global $history_properties;

	$props = 'wdt:' . join(' wdt:', array_keys($history_properties));

	$edges    = array();
	$seen     = array($id => true);
	$frontier = array($id);
	$depth    = 0;

	while (count($frontier) > 0 && $depth < HISTORY_MAX_DEPTH && count($seen) < HISTORY_MAX_NODES)
	{
		$query = 'PREFIX wd: <http://www.wikidata.org/entity/>
PREFIX wdt: <http://www.wikidata.org/prop/direct/>
SELECT DISTINCT ?s ?p ?o WHERE {
  VALUES ?n { ' . values($frontier) . ' }
  VALUES ?p { ' . $props . ' }
  { ?n ?p ?o . BIND(?n AS ?s) }
  UNION
  { ?s ?p ?n . BIND(?n AS ?o) }
}';

		$next = array();

		foreach (sparql($query) as $b)
		{
			$s = qid($b->s->value);
			$o = qid($b->o->value);
			$p = qid($b->p->value);

			if (!preg_match('/^Q\d+$/', $s) || !preg_match('/^Q\d+$/', $o) || $s == $o)
			{
				continue;
			}

			$info = $history_properties[$p];
			list($from, $to) = $info['flip'] ? array($o, $s) : array($s, $o);

			$edges[$from . '|' . $to . '|' . $info['type']] = array(
				'from' => $from,
				'to'   => $to,
				'type' => $info['type'],
			);

			foreach (array($s, $o) as $q)
			{
				if (!isset($seen[$q]))
				{
					$seen[$q] = true;
					$next[]   = $q;
				}
			}
		}

		$frontier = $next;
		$depth++;
	}

	// a succession edge can be stated as both "replaced by" and "replaces",
	// keep just one, and drop "has part" if the same pair is also a succession
	foreach ($edges as $key => $edge)
	{
		if ($edge['type'] == 'part' && isset($edges[$edge['from'] . '|' . $edge['to'] . '|succession']))
		{
			unset($edges[$key]);
		}
	}

	return array(array_keys($seen), array_values($edges));
}

//----------------------------------------------------------------------------------------
// Labels and years for each node
function get_nodes($qids)
{
	$nodes = array();
	foreach ($qids as $q)
	{
		$nodes[$q] = array('label' => $q, 'start' => null, 'end' => null);
	}

	foreach (array_chunk($qids, 100) as $chunk)
	{
		$query = 'PREFIX wd: <http://www.wikidata.org/entity/>
PREFIX wdt: <http://www.wikidata.org/prop/direct/>
SELECT ?n (SAMPLE(?label) AS ?l) (MIN(YEAR(?s)) AS ?start) (MAX(YEAR(?e)) AS ?end) WHERE {
  VALUES ?n { ' . values($chunk) . ' }
  OPTIONAL { ?n rdfs:label ?label . FILTER(LANG(?label) = "en") }
  OPTIONAL { ?n wdt:P571|wdt:P580 ?s . }
  OPTIONAL { ?n wdt:P576|wdt:P582 ?e . }
}
GROUP BY ?n';

		foreach (sparql($query) as $b)
		{
			$q = qid($b->n->value);
			if (isset($b->l->value))     { $nodes[$q]['label'] = $b->l->value; }
			if (isset($b->start->value)) { $nodes[$q]['start'] = (int)$b->start->value; }
			if (isset($b->end->value))   { $nodes[$q]['end']   = (int)$b->end->value; }
		}
	}

	return $nodes;
}

//----------------------------------------------------------------------------------------
function wrap_label($text, $width = 30)
{
	return wordwrap($text, $width, "\n", true);
}

//----------------------------------------------------------------------------------------
function dot_string($text)
{
	$text = str_replace(array('\\', '"'), array('\\\\', '\\"'), $text);
	return '"' . str_replace("\n", '\n', $text) . '"';
}

//----------------------------------------------------------------------------------------
function write_dot($id, $nodes, $edges)
{
	global $config;

	// order nodes by start year so GraphViz tends to place them in time order
	uasort($nodes, function($a, $b) {
		$x = $a['start'] === null ? PHP_INT_MAX : $a['start'];
		$y = $b['start'] === null ? PHP_INT_MAX : $b['start'];
		return $x - $y;
	});

	$dot = "digraph G {\n";
	$dot .= "  graph [rankdir=TB, bgcolor=\"transparent\", nodesep=0.25, ranksep=0.35, pad=0.1];\n";
	$dot .= "  node [shape=box, style=\"rounded,filled\", fillcolor=\"#fafafa\", color=\"#9e9e9e\", penwidth=0.8, fontname=\"Helvetica\", fontsize=10, fontcolor=\"#212121\", margin=\"0.12,0.05\"];\n";
	$dot .= "  edge [color=\"#757575\", penwidth=0.9, arrowsize=0.6];\n";

	foreach ($nodes as $q => $node)
	{
		$label = wrap_label($node['label']);

		if ($node['start'] !== null || $node['end'] !== null)
		{
			$label .= "\n" . ($node['start'] !== null ? $node['start'] : '?')
				. "\xE2\x80\x93" // en dash
				. ($node['end'] !== null ? $node['end'] : '');
		}

		$attrs = array(
			'label='   . dot_string($label),
			'tooltip=' . dot_string($node['label'] . ' (' . $q . ')'),
		);

		if ($q == $id)
		{
			$attrs[] = 'fillcolor="#26a69a", color="#00796b", fontcolor="white", penwidth=1.2';
		}
		else
		{
			$attrs[] = 'URL=' . dot_string($config['web_root'] . $q);
			$attrs[] = 'target="_top"';
		}

		$dot .= '  ' . $q . ' [' . join(', ', $attrs) . "];\n";
	}

	foreach ($edges as $edge)
	{
		$dot .= '  ' . $edge['from'] . ' -> ' . $edge['to'];
		if ($edge['type'] == 'part')
		{
			// whole -> part, drawn as a light dashed line with a diamond at the whole
			$dot .= ' [style=dashed, color="#bdbdbd", dir=back, arrowtail=odiamond]';
		}
		$dot .= ";\n";
	}

	$dot .= "}\n";

	return $dot;
}

//----------------------------------------------------------------------------------------

$id = isset($_REQUEST['id']) ? $_REQUEST['id'] : 'Q26714324';

if (!preg_match('/^Q\d+$/', $id))
{
	http_response_code(400);
	header('Content-type: text/plain; charset=utf-8');
	echo 'Bad id';
	exit();
}

$cache_file = HISTORY_CACHE_DIR . '/' . $id . '.dot';
$have_cache = file_exists($cache_file);
$refresh    = isset($_REQUEST['refresh']);

if ($have_cache && !$refresh && (time() - filemtime($cache_file) < HISTORY_CACHE_TTL))
{
	$dot = file_get_contents($cache_file);
}
else
{
	try
	{
		list($qids, $edges) = get_edges($id);
		$nodes = get_nodes($qids);
		$dot   = write_dot($id, $nodes, $edges);

		if (!is_dir(HISTORY_CACHE_DIR))
		{
			@mkdir(HISTORY_CACHE_DIR, 0775, true);
		}
		@file_put_contents($cache_file, $dot, LOCK_EX);
	}
	catch (Exception $e)
	{
		if ($have_cache)
		{
			// stale is better than nothing
			$dot = file_get_contents($cache_file);
		}
		else
		{
			fail($e->getMessage());
		}
	}
}

header('Content-type: text/plain; charset=utf-8');
echo $dot;

?>
