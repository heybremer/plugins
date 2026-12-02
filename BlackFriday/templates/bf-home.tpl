<section id="bf-home" class="bf-home" aria-label="{$bf.tag|escape:'html'}">
    <div class="bf-home__bg" aria-hidden="true"></div>
    <div class="bf-home__inner">
        <div class="bf-home__hero">
            <p class="bf-home__kicker">Nur für kurze Zeit</p>
            <h2 class="bf-home__title"><span>{$bf.homeTitle|escape:'html'}</span></h2>
            {if $bf.max !== '0' && empty($bf.superMax) && !$bf.noPct}
                <p class="bf-home__max">bis zu <strong>-{$bf.max}%</strong></p>
            {/if}
            {if $bf.homeSub !== ''}<p class="bf-home__sub">{$bf.homeSub|escape:'html'}</p>{/if}
            {if $bf.endIso !== ''}
                <div class="bf-countdown bf-countdown--big" data-bf-end="{$bf.endIso|escape:'html'}" aria-label="Aktion endet in">
                    <div><b data-u="d">00</b><small>Tage</small></div>
                    <div><b data-u="h">00</b><small>Std</small></div>
                    <div><b data-u="m">00</b><small>Min</small></div>
                    <div><b data-u="s">00</b><small>Sek</small></div>
                </div>
            {/if}
            <a class="bf-home__cta" href="#bf-deals">Zu den {$bf.name|escape:'html'}-Deals &darr;</a>
        </div>
        <div id="bf-deals" class="bf-home__anchor"></div>
        {foreach $bfCategories as $g}
            <div class="bf-home__group{if $g.oneRow} bf-home__group--row{/if}">
                <h3 class="bf-home__group-title"><span>{$g.title|escape:'html'}</span></h3>
                <div class="bf-home__grid">
                    {foreach $g.items as $c}
                        <a class="bf-cat" href="{$c.url|escape:'html'}">
                            {if $bf.noPct}<span class="bf-cat__badge bf-cat__badge--label">{$bf.badge|escape:'html'}</span>{elseif !empty($c.super)}<span class="bf-cat__badge bf-cat__badge--super">Advent-Superangebot</span>{else}<span class="bf-cat__badge">-{$c.pct}%</span>{/if}
                            {if $c.img !== ''}
                                <img class="bf-cat__img" src="{$c.img|escape:'html'}" alt="" loading="lazy" width="240" height="160">
                            {else}
                                <span class="bf-cat__img bf-cat__img--empty" aria-hidden="true">%</span>
                            {/if}
                            <span class="bf-cat__top">{$g.title|escape:'html'}</span>
                            <span class="bf-cat__name">{$c.name|escape:'html'}</span>
                            {if $c.sub !== ''}<span class="bf-cat__sub">{$c.sub|escape:'html'}</span>{/if}
                            <span class="bf-cat__go">Zu den Deals &rarr;</span>
                        </a>
                    {/foreach}
                </div>
                {if $g.oneRow}
                    <div class="bf-home__more"><a class="bf-home__more-btn" href="{$bfShopUrl}/{$bf.slug|escape:'html'}">Mehr {$g.title|escape:'html'} &rarr;</a></div>
                {/if}
            </div>
        {/foreach}
    </div>
</section>
