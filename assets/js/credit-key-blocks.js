( function() {
    const registry = ( window.wc && window.wc.wcBlocksRegistry ) || ( window.wcBlocksRegistry ) || {};
    const registerPaymentMethod = registry.registerPaymentMethod || ( window.wc && window.wc.wcBlocksRegistry && window.wc.wcBlocksRegistry.registerPaymentMethod );
    const wcSettings = ( window.wc && window.wc.wcSettings ) || ( window.wcSettings );
    const settings = wcSettings && wcSettings.getSetting ? wcSettings.getSetting( 'credit_key_data', {} ) : {};

    if ( ! registerPaymentMethod || ! settings ) {
        return;
    }

    const Label = () => {
        const children = [ settings.title || 'Credit Key' ];
        if ( settings.icon ) {
            children.push(
                wp.element.createElement(
                    'img',
                    { key: 'ck-icon', src: settings.icon, alt: settings.title || 'Credit Key', className: 'ck-block-icon' }
                )
            );
        }
        return wp.element.createElement( 'span', { className: 'ck-label' }, children );
    };

    const Content = () => {
        return wp.element.createElement( 'div', { className: 'ck-content' }, settings.description || '' );
    };

    const eligibilityDeadlineMs = 2500;
    let eligibilityRequest;

    const requestEligibility = async () => {
        const controller = new AbortController();
        let timer;
        const deadline = new Promise( resolve => {
            timer = setTimeout( () => {
                resolve( false );
                controller.abort();
            }, eligibilityDeadlineMs );
        } );

        try {
            const request = fetch( settings.eligibilityUrl, {
                method: 'POST',
                credentials: 'same-origin',
                signal: controller.signal,
            } )
                .then( response => response.ok ? response.json() : {} )
                .then( data => data.isEligible );
            const eligible = await Promise.race( [ request, deadline ] );
            if ( eligible === null ) {
                eligibilityRequest = undefined;
            }
            return eligible === true;
        } catch {
            return false;
        } finally {
            clearTimeout( timer );
        }
    };

    const isAboveMinimum = ( cartTotals ) => {
        const total = parseInt( cartTotals.total_price, 10 ) / 10 ** ( cartTotals.currency_minor_unit ?? 2 );
        return total > ( settings.minCheckout || 0 );
    };

    const isLiveCartAboveMinimum = () => isAboveMinimum(
        wp.data.select( window.wc.wcBlocksData.CART_STORE_KEY ).getCartTotals()
    );

    const canMakePayment = ( { cartTotals } ) => {
        if ( ! isAboveMinimum( cartTotals ) || ! isLiveCartAboveMinimum() ) {
            return false;
        }
        if ( typeof settings.isEligible === 'boolean' ) {
            return settings.isEligible;
        }
        if ( ! eligibilityRequest ) {
            eligibilityRequest = requestEligibility();
        }
        return eligibilityRequest.then( eligible => eligible && isLiveCartAboveMinimum() );
    };

    registerPaymentMethod( {
        name: 'credit_key',
        label: wp.element.createElement( Label ),
        content: wp.element.createElement( Content ),
        edit: wp.element.createElement( Content ),
        canMakePayment,
        ariaLabel: settings.title || 'Credit Key',
        icons: settings.icon ? [ settings.icon ] : [],
        supports: {
            features: [ 'products', 'refunds' ]
        },
    } );
} )();
