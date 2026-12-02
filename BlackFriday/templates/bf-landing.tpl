<div id="bf-landing" class="bf-landing">
    <section class="bf-landing__hero" aria-label="{$bf.tag|escape:'html'}">
        <div class="bf-landing__hero-bg" aria-hidden="true"></div>
        <div class="bf-landing__hero-inner">
            <p class="bf-landing__kicker"><span>Nur für kurze Zeit</span></p>
            <h1 class="bf-landing__title">{$bf.titleA|escape:'html'} <span>{$bf.titleB|escape:'html'}</span></h1>
            {if $bf.max !== '0' && empty($bf.superMax) && !$bf.noPct}
                <p class="bf-landing__max">bis zu <strong>-{$bf.max}%</strong> auf ausgewählte Sitzbezüge</p>
            {/if}
            {if $bf.homeSub !== ''}<p class="bf-landing__sub">{$bf.homeSub|escape:'html'}</p>{/if}
            {if $bf.endIso !== ''}
                <div class="bf-countdown bf-countdown--big bf-landing__countdown" data-bf-end="{$bf.endIso|escape:'html'}" aria-label="Aktion endet in">
                    <div><b data-u="d">00</b><small>Tage</small></div>
                    <div><b data-u="h">00</b><small>Std</small></div>
                    <div><b data-u="m">00</b><small>Min</small></div>
                    <div><b data-u="s">00</b><small>Sek</small></div>
                </div>
            {/if}
            <div class="bf-landing__ctas">
                <a class="bf-landing__btn" href="#bf-l-finder">Fahrzeug wählen &darr;</a>
                {if $bfCategories}<a class="bf-landing__btn bf-landing__btn--ghost" href="#bf-l-cats">Alle Kategorien &darr;</a>{/if}
            </div>
        </div>
    </section>

    <section id="bf-l-finder" class="bf-landing__section bf-landing__finder">
        <h2 class="bf-landing__h2"><span>Passend für Ihr Fahrzeug</span></h2>
        <p class="bf-landing__finder-sub">Fahrzeug wählen und direkt die passenden {$bf.name|escape:'html'}-Sitzbezüge sehen.</p>
        <div class="bf-landing__finder-box"><div id="bf-micro-slot"></div></div>
    </section>

    {if $bfCategories}
        <section id="bf-l-cats" class="bf-landing__section bf-landing__section--cats">
            <div class="bf-landing__head">
                <h2 class="bf-landing__h2"><span>Alle {$bf.name|escape:'html'}-Kategorien</span></h2>
                {if $bfCategories|count > 1}
                    <div class="bf-landing__chips" role="group" aria-label="Kategorien filtern">
                        <button type="button" class="bf-chip is-active" data-bf-group-tab="">Alle</button>
                        {foreach $bfCategories as $g}
                            <button type="button" class="bf-chip" data-bf-group-tab="{$g@index}">{$g.title|escape:'html'}</button>
                        {/foreach}
                    </div>
                {/if}
            </div>
            {foreach $bfCategories as $g}
                <div class="bf-home__group" data-bf-group="{$g@index}">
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
                </div>
            {/foreach}
        </section>
    {/if}

    <section class="bf-landing__konfig">
        <div>
            <h2>Nicht sicher, welcher Bezug passt?</h2>
            <p>Mit unserem Konfigurator finden Sie in wenigen Klicks die passenden Sitzbezüge für Ihr Fahrzeug &ndash; inklusive {$bf.name|escape:'html'}-Preis.</p>
        </div>
        <a class="bf-landing__btn" href="{$bfShopUrl}/#womosi-fk-konfigurator-anchor">Zum Konfigurator &rarr;</a>
    </section>
</div>
