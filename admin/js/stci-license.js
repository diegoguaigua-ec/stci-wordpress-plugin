jQuery(document).ready(function($) {
    
    // Activar licencia
    $('#stci-activate-license').on('click', function() {
        var licenseKey = $('#stci-license-key').val().trim();
        
        if (!licenseKey) {
            showLicenseFeedback('Ingresa una clave de licencia', 'error');
            return;
        }
        
        $(this).prop('disabled', true).text('Activando...');
        
        $.post(STCI.ajax, {
            action: 'stci_activate_license',
            nonce: STCI.nonce,
            license_key: licenseKey
        }, function(response) {
            if (response.success) {
                showLicenseFeedback('Licencia activada correctamente. Recargando página...', 'success');
                setTimeout(function() {
                    location.reload();
                }, 2000);
            } else {
                showLicenseFeedback(response.data.message || 'Error al activar licencia', 'error');
                $('#stci-activate-license').prop('disabled', false).text('Activar Licencia');
            }
        }).fail(function() {
            showLicenseFeedback('Error de conexión', 'error');
            $('#stci-activate-license').prop('disabled', false).text('Activar Licencia');
        });
    });
    
    // Verificar licencia
    $('#stci-check-license').on('click', function() {
        $(this).prop('disabled', true).text('Verificando...');
        
        $.post(STCI.ajax, {
            action: 'stci_check_license',
            nonce: STCI.nonce
        }, function(response) {
            if (response.success) {
                showLicenseFeedback(response.data.message, response.data.valid ? 'success' : 'error');
                if (response.data.valid) {
                    setTimeout(function() {
                        location.reload();
                    }, 1500);
                }
            } else {
                showLicenseFeedback('Error al verificar licencia', 'error');
            }
            $('#stci-check-license').prop('disabled', false).text('Verificar Ahora');
        });
    });
    
    // Desactivar licencia
    $('#stci-deactivate-license').on('click', function() {
        if (!confirm('¿Estás seguro de que quieres desactivar la licencia?')) {
            return;
        }
        
        $(this).prop('disabled', true).text('Desactivando...');
        
        $.post(STCI.ajax, {
            action: 'stci_deactivate_license',
            nonce: STCI.nonce
        }, function(response) {
            showLicenseFeedback('Licencia desactivada. Recargando página...', 'success');
            setTimeout(function() {
                location.reload();
            }, 2000);
        });
    });
    
    // Permitir activar con Enter
    $('#stci-license-key').on('keypress', function(e) {
        if (e.which === 13) {
            $('#stci-activate-license').click();
        }
    });
    
    function showLicenseFeedback(message, type) {
        var $feedback = $('#stci-license-feedback');
        $feedback.removeClass('notice-success notice-error notice-info')
                .addClass('notice notice-' + (type === 'success' ? 'success' : type === 'error' ? 'error' : 'info'))
                .html('<p>' + message + '</p>')
                .show();
        
        setTimeout(function() {
            $feedback.fadeOut();
        }, 5000);
    }
});