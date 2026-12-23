{* VpnHood! IAP — "Your premium codes": the account's inventory page.
   The app is handed ONE code or nothing and shows no list; someone who owns several manages them
   HERE, next to their invoices.

   There is no picker any more and no "active" badge: nothing is stored as the selection, so the
   ranking recomputes on every check-in — whatever is being paid for right now first, then the best
   of the rest. The one thing this page decides is whether a code may be chosen at all, and the
   account's ONE upload slot appears as a row with no service behind it.

   Layout: one row per code (code and its marks, then its date, then its actions), which wraps to a
   stack on a phone. Classes are Bootstrap 3's and 4's side by side, as a partner's install may run
   either kind of theme; the few rules below only lay out, colours stay the theme's. *}

{literal}<style>
  .vh-codes .vh-code { display: flex; flex-wrap: wrap; align-items: center; gap: .75rem 1.5rem; }
  .vh-codes .vh-code-main { flex: 1 1 15rem; min-width: 0; }
  .vh-codes .vh-code-value { font-family: SFMono-Regular, Consolas, "Liberation Mono", Menlo, monospace;
    font-size: 1.05rem; white-space: nowrap; color: inherit; background: none; padding: 0; }
  .vh-codes .vh-code-marks { display: flex; flex-wrap: wrap; align-items: center; gap: .25rem .5rem; margin-top: .35rem; }
  .vh-codes .vh-code-date { flex: 0 0 9.5rem; }
  .vh-codes .vh-code-label { display: block; font-size: .8em; opacity: .7; }
  .vh-codes .vh-code-actions { flex: 0 0 auto; min-width: 9rem; display: flex; flex-wrap: wrap; align-items: flex-start;
    justify-content: flex-end; gap: .5rem; margin-inline-start: auto; }
  /* an opened Remove takes a line of its own under the row, so nothing beside it moves */
  .vh-codes .vh-code-actions:has(> .vh-code-remove[open]) { flex-basis: 100%; }
  .vh-codes .vh-code:has(.vh-code-remove[open]) .vh-code-date { margin-inline-end: 10.5rem; }
  .vh-codes .vh-code-actions form { margin: 0; }
  .vh-codes .vh-code-remove > summary { list-style: none; cursor: pointer; }
  .vh-codes .vh-code-remove > summary::-webkit-details-marker { display: none; }
  .vh-codes .vh-code-remove[open] > summary { display: none; }
  .vh-codes .vh-code-remove form { max-width: 20rem; }
  .vh-codes .vh-code-remove p { margin: 0 0 .5rem; }
  .vh-codes .vh-code-add { max-width: 32rem; }
  .vh-codes hr { margin: 1.75rem 0; opacity: .25; }
  @media (max-width: 575.98px) {
    /* a phone: the code on its own line, then its date with its buttons at the right */
    .vh-codes .vh-code-main { flex-basis: 100%; }
    .vh-codes .vh-code-date { flex: 1 1 auto; }
    .vh-codes .vh-code-actions { min-width: 0; }
    .vh-codes .vh-code-add .input-group { flex-wrap: wrap; gap: .5rem; }
    .vh-codes .vh-code-add .input-group > .form-control { flex: 1 1 100%; width: 100%; }
    .vh-codes .vh-code-add .input-group-append { width: 100%; margin: 0; }
    .vh-codes .vh-code-add .input-group-append .btn { width: 100%; margin: 0; }
    .vh-codes .vh-code:has(.vh-code-remove[open]) .vh-code-date { margin-inline-end: 0; }
  }
</style>{/literal}

<div class="card vh-codes">
  <div class="card-body">
    {* No heading of its own: the theme prints the page title ("Your premium codes") above. *}
    {if $error}
      <div class="alert alert-danger" role="alert">{$error|escape}</div>
    {/if}
    {if $notice}
      <div class="alert alert-success" role="alert">{$notice|escape}</div>
    {/if}

    <p class="text-muted">
      One code serves your account at a time, and your signed-in devices pick it up automatically.
      Whatever you are <strong>paying for right now</strong> is always used first, then your other
      website codes, and last the code you added yourself. If a code stops working, your app moves
      to the next one on its own.
    </p>

    {if $codes}
      <ul class="list-group">
        {foreach $codes as $code}
          <li class="list-group-item vh-code">
            <div class="vh-code-main">
              <code class="vh-code-value" dir="ltr">{$code.display|escape}</code>
              {if $code.uploaded || $code.storeLabel || !$code.isAutoSelectable || $code.rejected}
                <div class="vh-code-marks">
                  {if $code.uploaded}
                    <span class="label label-info badge badge-info">Added by you</span>
                  {/if}
                  {if !$code.isAutoSelectable}
                    <span class="label label-default badge badge-secondary">Kept for later</span>
                  {/if}
                  {if $code.rejected}
                    <span class="label label-warning badge badge-warning">Refused by the server</span>
                  {/if}
                  {* An app-store subscription is billed and cancelled only at its store (lifecycle
                     §8) — an account holding two sees both here, each naming its own store. *}
                  {if $code.storeLabel}
                    <span class="small text-muted">Billed via {$code.storeLabel|escape}: renewal and cancellation are there</span>
                  {/if}
                </div>
              {/if}
            </div>

            <div class="vh-code-date">
              <span class="vh-code-label">Valid until</span>
              {* An added code has nothing behind it here to ask; the app shows its date once it connects. *}
              {if $code.expiresAt}{$code.expiresAt|substr:0:10|escape}
              {elseif $code.uploaded}<span class="text-muted">Shown in the app</span>
              {else}<span class="text-muted">Starts on first use</span>{/if}
            </div>

            <div class="vh-code-actions">
              {* Reversible, and it deletes nothing: a device already using the code keeps it
                 until it expires — this only stops the code being handed out again. *}
              {if !$code.uploaded}
                <form method="post" action="index.php?m=vpnhoodiap&action=codes">
                  <input type="hidden" name="do" value="auto-select">
                  <input type="hidden" name="token" value="{$csrf|escape}">
                  <input type="hidden" name="serviceId" value="{$code.serviceId|escape}">
                  <input type="hidden" name="isAutoSelectable" value="{if $code.isAutoSelectable}no{else}yes{/if}">
                  <button type="submit" class="btn btn-default btn-outline-secondary btn-sm">
                    {if $code.isAutoSelectable}Keep for later{else}Use again{/if}
                  </button>
                </form>
              {/if}
              {* Refused once, and put back by hand: a rejection skips a code, it never deletes
                 one, so the way back is always open. Adding the code again does the same thing. *}
              {if $code.rejected}
                <form method="post" action="index.php?m=vpnhoodiap&action=codes">
                  <input type="hidden" name="do" value="retry-import">
                  <input type="hidden" name="token" value="{$csrf|escape}">
                  <input type="hidden" name="accessCode" value="{$code.accessCode|escape}">
                  <button type="submit" class="btn btn-default btn-outline-secondary btn-sm">Try again</button>
                </form>
              {/if}
              {* The confirmation is a step in the page, with no script: Remove opens it. *}
              {if $code.uploaded}
                <details class="vh-code-remove">
                  <summary class="btn btn-default btn-outline-danger btn-sm">Remove</summary>
                  <form method="post" action="index.php?m=vpnhoodiap&action=codes">
                    <input type="hidden" name="do" value="remove-import">
                    <input type="hidden" name="token" value="{$csrf|escape}">
                    <input type="hidden" name="confirm" value="yes">
                    <p class="small">
                      Remove this code from your account and your signed-in devices? It keeps working
                      for anyone who still has it, and you can add it again.
                    </p>
                    <button type="submit" class="btn btn-danger btn-sm">Yes, remove it</button>
                  </form>
                </details>
              {/if}
            </div>
          </li>
        {/foreach}
      </ul>
      {if $hasBought}
      <p class="small text-muted mt-3">
        Bought a code to give away? Use <em>Keep for later</em> so it isn't picked for your own
        devices, then send the code itself. Nothing on this page moves with it.
      </p>
      {/if}
    {else}
      <p class="text-muted">No premium codes are attached to this account yet.</p>
    {/if}

    <hr>

    <h3 class="h5">Add a code</h3>
    <p>
      Got a premium code from a reseller, as a gift, or with a purchase under another email address?
      Add it here, and every device signed in to this account can use it, iPhone, iPad, Mac and
      Apple TV included. Your account keeps <strong>one</strong> added code: a new one replaces it,
      and the old code keeps working for anyone using it.
    </p>
    <form method="post" action="index.php?m=vpnhoodiap&action=codes" class="vh-code-add">
      <input type="hidden" name="do" value="import">
      <input type="hidden" name="token" value="{$csrf|escape}">
      <label for="vpnhoodiap-import-code">Premium code</label>
      <div class="input-group">
        <input type="text" class="form-control" id="vpnhoodiap-import-code" name="accessCode" dir="ltr"
               placeholder="XXXX-XXXX-XXXX-XXXX-XXXX" autocomplete="off" autocapitalize="off"
               spellcheck="false" maxlength="64" required>
        <span class="input-group-btn input-group-append">
          <button type="submit" class="btn btn-primary">Add code</button>
        </span>
      </div>
    </form>
  </div>
</div>
