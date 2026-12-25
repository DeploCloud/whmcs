{if $deplo_message}
    <div class="alert alert-info">{$deplo_message|escape:'html'}</div>
{/if}
{if $deplo_state}
    <div class="row">
        <div class="col-sm-5">{$deplo_text.status|escape:'html'}</div>
        <div class="col-sm-7">{$deplo_state|escape:'html'}</div>
    </div>
{/if}
{if $deplo_url}
    <div class="row">
        <div class="col-sm-5">{$deplo_text.address|escape:'html'}</div>
        <div class="col-sm-7"><a href="{$deplo_url|escape:'html'}" target="_blank" rel="noopener">{$deplo_url|escape:'html'}</a></div>
    </div>
{/if}
{if $deplo_ips}
    <div class="row">
        <div class="col-sm-5">{$deplo_text.ip|escape:'html'}</div>
        <div class="col-sm-7">{$deplo_ips|escape:'html'}</div>
    </div>
{/if}
{if $deplo_can_enter}
    <p>
        <a href="clientarea.php?action=productdetails&amp;id={$deplo_service_id}&amp;dosinglesignon=1" target="_blank" rel="noopener" class="btn btn-primary">{$deplo_text.open|escape:'html'}</a>
    </p>
{/if}
