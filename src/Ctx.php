<?php
namespace Proofhound;

// Per-run context: the ledger, the data clients, and the live step trace
// that streams to the browser while the agent works.
class Ctx
{
    public $L;
    public $cg;
    public $sol;
    public $jup;
    private $emitter;
    // Appended to step labels while one run handles several subjects.
    public $tag = '';
    // The id the report will be saved under, for skills that link other runs back to it.
    public $runId = null;
    private $steps = [];
    private $seq = 0;

    public function __construct($emitter = null)
    {
        $this->L = new Ledger();
        $this->cg = new CoinGecko($this->L);
        $this->sol = new Solana($this->L);
        $this->jup = new Jupiter($this->L);
        $this->emitter = $emitter;
        $self = $this;
        $this->L->onEvent(function ($type, $data) use ($self) {
            if ($type === 'call') {
                $self->emit('call', [
                    'id' => $data['id'],
                    'source' => $data['source'],
                    'label' => $data['label'],
                    'endpoint' => $data['endpoint'],
                    'ok' => $data['ok'],
                    'ms' => $data['ms'],
                    'cached' => $data['cached'],
                ]);
            }
        });
    }

    public function emit(string $type, array $data = []): void
    {
        if ($this->emitter) {
            call_user_func($this->emitter, $type, $data);
        }
    }

    public function begin(string $kind, string $label): int
    {
        $id = ++$this->seq;
        if ($this->tag !== '') {
            $label .= ' (' . $this->tag . ')';
        }
        $this->steps[$id] = ['id' => $id, 'kind' => $kind, 'label' => $label, 'status' => 'running', 'detail' => '', 'started' => microtime(true), 'ms' => 0, 'calls' => []];
        $this->emit('step', $this->publicStep($id));
        return $id;
    }

    public function end(int $id, string $status = 'ok', string $detail = ''): void
    {
        if (!isset($this->steps[$id])) {
            return;
        }
        $this->steps[$id]['status'] = $status;
        $this->steps[$id]['detail'] = $detail;
        $this->steps[$id]['ms'] = (int) round((microtime(true) - $this->steps[$id]['started']) * 1000);
        $this->emit('step', $this->publicStep($id));
    }

    private function publicStep(int $id): array
    {
        $s = $this->steps[$id];
        unset($s['started']);
        return $s;
    }

    public function steps(): array
    {
        $out = [];
        foreach ($this->steps as $id => $s) {
            $out[] = $this->publicStep($id);
        }
        return $out;
    }
}
