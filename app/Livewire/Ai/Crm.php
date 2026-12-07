<?php

namespace App\Livewire\Ai;

use App\Models\InstanceSettings;
use App\Services\CrmServer;
use App\Services\WhatsappGateway;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Fork-only: the CRM page. Starts the WhatsApp CRM (App\Services\CrmServer), opens it and manages its logins.
 */
class Crm extends Component
{
    #[Locked]
    public string $state = 'off';

    #[Locked]
    public bool $linked = false;

    #[Locked]
    public string $log = '';

    public string $domain = '';

    public string $email = '';

    public string $password = '';

    public function mount()
    {
        if (! isInstanceAdmin()) {
            return redirect()->route('dashboard');
        }
        $this->refreshState();
        if ($this->domain === '') {
            $panelHost = (string) parse_url((string) InstanceSettings::get()->fqdn, PHP_URL_HOST);
            $this->domain = str_contains($panelHost, '.') ? 'crm.'.(substr_count($panelHost, '.') > 1 ? substr($panelHost, strpos($panelHost, '.') + 1) : $panelHost) : '';
        }
        $this->email = (string) auth()->user()->email;
    }

    public function hydrate(): void
    {
        abort_unless(isInstanceAdmin(), 403);
    }

    public function refreshState(): void
    {
        try {
            $crm = app(CrmServer::class);
            $status = $crm->status();
            $this->state = $status['state'];
            $this->domain = $status['domain'] ?: $this->domain;
            $this->log = in_array($this->state, ['starting', 'failed'], true) ? $crm->startLog() : '';
            $this->linked = app(WhatsappGateway::class)->isLinked();
        } catch (\Throwable $e) {
            handleError($e, $this);
        }
    }

    public function start(): void
    {
        try {
            $this->domain = strtolower(trim($this->domain));
            app(CrmServer::class)->start($this->domain);
            $this->state = 'starting';
            $this->dispatch('success', 'The CRM is starting. The first start takes a few minutes.');
        } catch (\Throwable $e) {
            handleError($e, $this);
        }
    }

    public function stop(): void
    {
        try {
            app(CrmServer::class)->stop();
            $this->state = 'off';
        } catch (\Throwable $e) {
            handleError($e, $this);
        }
    }

    public function saveLogin(): void
    {
        $this->validate(['email' => 'required|email', 'password' => 'required|string|min:8|max:72']);
        try {
            app(CrmServer::class)->saveLogin($this->email, $this->password);
            $this->dispatch('success', 'Login saved. You can sign in to the CRM now.');
        } catch (\Throwable $e) {
            handleError($e, $this);
        } finally {
            $this->password = '';
        }
    }

    public function render()
    {
        return view('livewire.ai.crm');
    }
}
