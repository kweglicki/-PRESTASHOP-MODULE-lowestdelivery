<div class="lowest-delivery lowest-delivery--{$lowest_delivery_type|escape:'html':'UTF-8'}">
    <div>
        <span class="lowest-delivery__label">
            {$lowest_delivery_message|escape:'html':'UTF-8'}
        </span>

        {if $lowest_delivery_price}
            <strong class="lowest-delivery__price">
                {$lowest_delivery_price|escape:'html':'UTF-8'}
            </strong>
        {/if}
    </div>

    {if isset($lowest_delivery_carrier) && $lowest_delivery_carrier}
        <div class="lowest-delivery__carrier">
            Dostawa: {$lowest_delivery_carrier|escape:'html':'UTF-8'}
        </div>
    {/if}
</div>