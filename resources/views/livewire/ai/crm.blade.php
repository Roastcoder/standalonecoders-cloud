<div @if ($state === 'starting') wire:poll.5s="refreshState" @endif>
    <x-slot:title>
        CRM | StandaloneCoders Cloud
    </x-slot>

    <div class="flex flex-wrap items-center gap-2 pb-4">
        <h1 class="mr-auto">WhatsApp CRM</h1>
        @if ($state === 'running')
            <a href="https://{{ $domain }}" target="_blank" rel="noopener" class="button">Open CRM</a>
            <x-forms.button wire:click="start">Update and restart</x-forms.button>
        @endif
        @if ($state !== 'off')
            <x-modal-confirmation title="Stop the CRM?" isErrorButton submitAction="stop" buttonTitle="Stop"
                :actions="['The CRM goes offline and new messages are not saved in it.', 'Its chats, contacts and logins stay on the server.']" :confirmWithText="false" :confirmWithPassword="false" step2ButtonText="Stop">
                <x-slot:trigger><button type="button" class="button">Stop</button></x-slot:trigger>
            </x-modal-confirmation>
        @endif
    </div>

    <div class="flex max-w-2xl flex-col gap-6">
        @unless ($linked)
            <x-callout type="warning" title="WhatsApp is not linked">
                The CRM sends and receives through the number linked in <a href="{{ route('settings.ai') }}" class="underline" {{ wireNavigate() }}>Settings &gt; AI assistant</a>.
            </x-callout>
        @endunless

        @if ($state === 'running')
            <form wire:submit="saveLogin" class="flex flex-col gap-3">
                <div>
                    <h2>Logins</h2>
                    <p class="text-sm">The CRM has its own login. The first one you create owns the linked WhatsApp number. To share it with a teammate, create a login for them here, then invite them in the CRM under Settings &gt; Members. An existing email gets the new password.</p>
                </div>
                <x-forms.input id="email" type="email" label="Email" required autocomplete="off" />
                <x-forms.input id="password" type="password" label="Password" helper="At least 8 characters." required autocomplete="new-password" />
                <div><x-forms.button type="submit" isHighlighted>Save login</x-forms.button></div>
            </form>
        @elseif ($state === 'starting')
            <p role="status">Starting. The first start downloads the CRM and sets up its database, which takes a few minutes.</p>
        @else
            <form wire:submit="start" class="flex flex-col gap-3">
                <p class="text-sm">A shared inbox, contacts, sales pipelines and automations for your linked WhatsApp number. It needs about 1 GB of memory.</p>
                <x-forms.input id="domain" label="Domain" placeholder="crm.example.com" helper="Point its DNS A record to this server before you start." required />
                <div><x-forms.button type="submit" isHighlighted>Start CRM</x-forms.button></div>
            </form>
        @endif

        @if ($state === 'failed')
            <x-callout type="danger" title="The CRM did not start">See the log below, then start it again.</x-callout>
        @endif
        @if ($log !== '')
            <pre class="overflow-x-auto rounded-lg border border-neutral-200 p-3 text-xs dark:border-white/[0.07]">{{ $log }}</pre>
        @endif

        <div class="text-sm">
            <h2>Good to know</h2>
            <ul class="list-disc pl-5">
                <li>Everyone who writes to your number appears in the CRM with their number, from now on. Groups and older chats do not.</li>
                <li>Replies you send from your phone, and automatic replies from this panel, do not show in the CRM.</li>
                <li>The CRM's bots answer only contacts you saved before they wrote, or tagged "Bot on"; nobody answers new numbers automatically. Chats the panel answers itself, such as the video menu, only show there. The loan bot's "login" works for everyone, and its passwords and OTPs never reach the CRM.</li>
                <li>Templates are sent as normal messages, a few seconds apart. Keep broadcasts small: WhatsApp blocks numbers that send in bulk.</li>
            </ul>
        </div>
    </div>
</div>
