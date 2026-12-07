<?php
namespace Proofhound;

// The evidence ledger. Every API call the agent makes is recorded as a call
// (C1, C2...) with its raw response. Every figure the agent may write is
// recorded as evidence (E1, E2...) that points at a call and a JSON path, or
// at a formula over other evidence. Writers may only print numbers that live here.
class Ledger
{
    private $calls = [];
    private $raw = [];
    private $evidence = [];
    private $index = [];
    private $callSeq = 0;
    private $evSeq = 0;
    private $listener = null;
    // Prefixes every label while several subjects share one ledger (Compare).
    public $prefix = '';

    public function onEvent(callable $fn): void
    {
        $this->listener = $fn;
    }

    private function emit(string $type, array $data): void
    {
        if ($this->listener) {
            call_user_func($this->listener, $type, $data);
        }
    }

    public function addCall(array $meta, $raw): string
    {
        $id = 'C' . (++$this->callSeq);
        $meta['id'] = $id;
        $this->calls[$id] = $meta;
        $this->raw[$id] = $raw;
        $this->emit('call', $meta);
        return $id;
    }

    public function call(string $id)
    {
        return isset($this->calls[$id]) ? $this->calls[$id] : null;
    }

    // Record a figure read straight from a response. Returns null when the value is missing,
    // so writers can skip a sentence instead of printing an unsupported number.
    public function add($call, string $label, $value, string $unit, string $path, array $opt = [])
    {
        if ($value === null || $call === null) {
            return null;
        }
        $label = $this->prefix . $label;
        $key = $call . '|' . $path . '|' . $label;
        if (isset($this->index[$key])) {
            return $this->index[$key];
        }
        $id = 'E' . (++$this->evSeq);
        $this->evidence[$id] = [
            'id' => $id,
            'label' => $label,
            'value' => $value,
            'unit' => $unit,
            'display' => isset($opt['display']) ? $opt['display'] : Format::display($value, $unit),
            'call' => $call,
            'path' => $path,
            'source' => isset($this->calls[$call]['source']) ? $this->calls[$call]['source'] : 'unknown',
            'formula' => null,
            'inputs' => [],
            'note' => isset($opt['note']) ? $opt['note'] : null,
        ];
        $this->index[$key] = $id;
        return $id;
    }

    // Record a figure computed from other evidence. The formula is shown to the reader.
    public function derive(string $label, $value, string $unit, string $formula, array $inputs, array $opt = [])
    {
        if ($value === null) {
            return null;
        }
        $label = $this->prefix . $label;
        $inputs = array_values(array_filter($inputs));
        $key = 'derived|' . $label . '|' . implode(',', $inputs) . '|' . $formula;
        if (isset($this->index[$key])) {
            return $this->index[$key];
        }
        $id = 'E' . (++$this->evSeq);
        $this->evidence[$id] = [
            'id' => $id,
            'label' => $label,
            'value' => $value,
            'unit' => $unit,
            'display' => isset($opt['display']) ? $opt['display'] : Format::display($value, $unit),
            'call' => isset($opt['call']) ? $opt['call'] : null,
            'path' => isset($opt['path']) ? $opt['path'] : null,
            'source' => 'derived',
            'formula' => $formula,
            'inputs' => $inputs,
            'note' => isset($opt['note']) ? $opt['note'] : null,
        ];
        $this->index[$key] = $id;
        return $id;
    }

    public function has($id): bool
    {
        return $id !== null && isset($this->evidence[$id]);
    }

    public function v($id)
    {
        return $this->has($id) ? $this->evidence[$id]['value'] : null;
    }

    public function d($id): string
    {
        return $this->has($id) ? $this->evidence[$id]['display'] : 'n/a';
    }

    // "display [E3]" for writers.
    public function t($id): string
    {
        if (!$this->has($id)) {
            return 'n/a';
        }
        return $this->evidence[$id]['display'] . ' [' . $id . ']';
    }

    public function evidence(): array
    {
        return $this->evidence;
    }

    public function calls(): array
    {
        return $this->calls;
    }

    public function raw(): array
    {
        return $this->raw;
    }

    // Rebuild a ledger from a stored report so new prose can be verified against it.
    public static function restore(array $evidence, array $calls): Ledger
    {
        $L = new Ledger();
        foreach ($calls as $c) {
            $L->calls[$c['id']] = $c;
        }
        foreach ($evidence as $e) {
            $L->evidence[$e['id']] = $e;
        }
        $L->evSeq = count($evidence);
        $L->callSeq = count($calls);
        return $L;
    }

    // Register an internal source (a previous report) as a call, so its values can be cited.
    public function addSource(string $label, string $url, $raw): string
    {
        return $this->addCall([
            'source' => 'proofhound',
            'label' => $label,
            'method' => 'GET',
            'endpoint' => $url,
            'url' => $url,
            'docs' => null,
            'status' => 200,
            'ok' => true,
            'error' => null,
            'ms' => 0,
            'cached' => false,
            'fetched_at' => iso_time(),
            'age' => 0,
        ], $raw);
    }

    public function count(): int
    {
        return count($this->evidence);
    }

    public function toArray(): array
    {
        return [
            'calls' => array_values($this->calls),
            'evidence' => array_values($this->evidence),
        ];
    }
}
