(function($){
  // --- recordar pestaña activa ---
  function activate(tab){
    $('.nav-tab').removeClass('nav-tab-active');
    $('.stci-tab').removeClass('active');
    $('.nav-tab[data-tab="'+tab+'"]').addClass('nav-tab-active');
    $('#tab-'+tab).addClass('active');
    try { localStorage.setItem('stci_active_tab', tab); } catch(e){}
  }
  $(document).on('click', '.nav-tab', function(e){
    e.preventDefault();
    activate($(this).data('tab'));
  });
  
  // NUEVO: Función para manejar errores de licencia en AJAX
  function handleLicenseError(xhr, action) {
    if (xhr.status === 403) {
      try {
        var response = JSON.parse(xhr.responseText);
        if (response.data && response.data.code === 'NO_LICENSE') {
          $('#stci-ajax-feedback').html('❌ Licencia requerida - <a href="#license" class="nav-tab">Activar licencia</a>');
          return true;
        }
      } catch(e) {
        // Si no se puede parsear JSON, continuar con manejo normal
      }
    }
    return false;
  }
  
  // CORREGIDO: Forzar General por defecto y remover localStorage
  $(function(){
    // NUEVO: Verificar si hay parámetro de error de licencia en URL
    var urlParams = new URLSearchParams(window.location.search);
    if (urlParams.get('error') === 'no_license') {
      // Activar pestaña de licencia automáticamente
      activate('license');
    } else {
      activate('general');
    }
    
    // SOLUCIÓN DIRECTA: En lugar de campos hidden, usar los datos iniciales del campo
    var currentEnv = $('#stci-env-select').val();
    var initialApiKey = $('#stci-api-key').val();
    
    // Cache simple - inicializar con valor actual
    var apiKeysCache = {
      test: currentEnv === 'test' ? initialApiKey : '',
      prod: currentEnv === 'prod' ? initialApiKey : ''
    };
    
    // Intentar cargar desde campos hidden si existen
    $('input[data-env]').each(function() {
      var env = $(this).data('env');
      var value = $(this).val();
      if (value) {
        apiKeysCache[env] = value;
      }
    });
    
    // Función para actualizar UI del entorno
    function updateEnvironmentUI(env) {
      var envName = env === 'test' ? 'Pruebas' : 'Producción';
      
      // Actualizar placeholder
      $('#stci-api-key').attr('placeholder', 'Pega tu API Key para ' + envName);
      
      // Actualizar texto "Entorno actual"
      $('.stci-env-current').text('Entorno actual: ' + envName);
      
      // Cargar API Key del entorno seleccionado
      var apiKeyForEnv = apiKeysCache[env] || '';
      $('#stci-api-key').val(apiKeyForEnv);
      
      // Mostrar aviso informativo
      var otherEnv = env === 'test' ? 'prod' : 'test';
      var otherEnvName = otherEnv === 'test' ? 'Pruebas' : 'Producción';
      var message = 'Entorno cambiado a ' + envName + '.';
      
      if (apiKeysCache[otherEnv]) {
        message += ' La API Key de ' + otherEnvName + ' se mantiene guardada.';
      }
      
      $('#stci-ajax-feedback').html('<em>' + message + '</em>');
    }
    
    // Evento cambio de entorno
    $('#stci-env-select').on('change', function() {
      var previousEnv = $(this).data('prev-env') || currentEnv;
      var newEnv = $(this).val();
      var currentApiKeyValue = $('#stci-api-key').val();
      
      // Guardar API Key del entorno anterior en cache
      if (currentApiKeyValue) {
        apiKeysCache[previousEnv] = currentApiKeyValue;
      }
      
      // Actualizar UI para nuevo entorno
      updateEnvironmentUI(newEnv);
      
      // Recordar entorno anterior para próximo cambio
      $(this).data('prev-env', newEnv);
    });
    
    // Inicializar
    $('#stci-env-select').data('prev-env', currentEnv);

    // Múltiples intentos de forzar el valor
    function forceApiKeyValue() {
      if (currentEnv && apiKeysCache[currentEnv]) {
        var apiKey = apiKeysCache[currentEnv];
        var $field = $('#stci-api-key');
        
        $field.val(apiKey);
        $field.attr('value', apiKey);
        
        return $field.val().length > 0;
      }
      return false;
    }

    // Intentar múltiples veces hasta que funcione
    forceApiKeyValue();

    setTimeout(function() {
      if (!forceApiKeyValue()) {
        setTimeout(function() {
          forceApiKeyValue();
        }, 1000);
      }
    }, 100);
    
    // Guardar cambios en cache cuando usuario modifica API Key
    $('#stci-api-key').on('input', function() {
      var env = $('#stci-env-select').val();
      apiKeysCache[env] = $(this).val();
    });
  });

  // --- Toggle API Key visibility ---
  var isApiKeyVisible = false;
  
  $(document).on('click', '#stci-toggle-api-key', function(e){
    e.preventDefault();
    
    var $input = $('#stci-api-key');
    var $button = $(this);
    
    if (!isApiKeyVisible) {
      // Mostrar API Key
      $input.attr('type', 'text');
      $button.text('Ocultar');
      $button.attr('title', 'Ocultar API Key');
      isApiKeyVisible = true;
    } else {
      // Ocultar API Key
      $input.attr('type', 'password');
      $button.text('Mostrar');
      $button.attr('title', 'Mostrar API Key');
      isApiKeyVisible = false;
    }
  });

  // --- Probar conexión - MODIFICADO con manejo de licencias ---
  $(document).on('click', '#stci-test-conn', function(){
    var $button = $(this);
    var originalText = $button.text();
    
    var $apiKeyField = $('#stci-api-key');
    var apiKey = '';
    
    // 1. Intentar del campo
    if ($apiKeyField.length && $apiKeyField.val()) {
      apiKey = $apiKeyField.val().trim();
    }
    
    // 2. Si no hay valor, intentar del cache
    if (!apiKey) {
      var currentEnv = $('#stci-env-select').val();
      apiKey = apiKeysCache[currentEnv] || '';
      
      // Si encontramos en cache, forzar al campo
      if (apiKey) {
        $apiKeyField.val(apiKey);
      }
    }
    
    if (!apiKey) {
      $('#stci-ajax-feedback').text('❌ Ingresa una API Key primero');
      return;
    }
    
    $button.prop('disabled', true).text('Probando...');
    $('#stci-ajax-feedback').text('Probando conexión...');
    
    $.post(STCI.ajax, { 
      action: 'stci_test_connection', 
      nonce: STCI.nonce,
      api_key: apiKey
    }, function(resp){
      if (resp && resp.success) {
        $('#stci-ajax-feedback').text('✅ ' + (resp.data && resp.data.message ? resp.data.message : 'OK'));
      } else {
        $('#stci-ajax-feedback').text('❌ ' + (resp && resp.data && resp.data.message ? resp.data.message : 'Error'));
      }
    }).fail(function(xhr) {
      if (!handleLicenseError(xhr, 'test_connection')) {
        $('#stci-ajax-feedback').text('❌ Error de conexión');
      }
    }).always(function() {
      $button.prop('disabled', false).text(originalText);
    });
  });

  // --- Listar bodegas - MODIFICADO con manejo de licencias ---
  $(document).on('click', '#stci-list-warehouses', function(){
    var $button = $(this);
    var originalText = $button.text();
    
    $button.prop('disabled', true).text('Listando...');
    $('#stci-ajax-feedback').text('Listando bodegas...');
    
    $.post(STCI.ajax, { 
      action:'stci_list_warehouses', 
      nonce:STCI.nonce 
    }, function(resp){
      if (!resp || !resp.success) {
        $('#stci-ajax-feedback').text('❌ ' + (resp && resp.data && resp.data.message ? resp.data.message : 'Error'));
        return;
      }
      var rows = resp.data || [];
      var $tb = $('#stci-warehouse-table tbody');
      $tb.empty();
      
      if (rows.length === 0) {
        $tb.append('<tr><td colspan="3"><em>No se encontraron bodegas</em></td></tr>');
      } else {
        rows.forEach(function(b){
          var id   = b.id || b._id || b.codigo || '';
          var name = b.nombre || b.name || '';
          var tokenName = 'stci_settings[warehouse_tokens]['+id+']';
          var html = '<tr data-bid="'+id+'">'
            + '<td>'+id+'</td>'
            + '<td>'+ (name ? name : '<em>—</em>') +'</td>'
            + '<td><input type="password" name="'+tokenName+'" class="regular-text" placeholder="Pega API Token de esta bodega" /></td>'
            + '</tr>';
          $tb.append(html);
        });
        
        // Actualizar select de bodega principal
        var $sel = $('#stci-warehouse-primary');
        $sel.empty().append('<option value="">— Seleccionar —</option>');
        rows.forEach(function(b){
          var id = b.id || b._id || b.codigo || '';
          if (id) $sel.append('<option value="'+id+'">'+id+'</option>');
        });
      }
      
      $('#stci-ajax-feedback').text('✅ ' + rows.length + ' bodegas cargadas. Completa los tokens y guarda.');
    }).fail(function(xhr) {
      if (!handleLicenseError(xhr, 'list_warehouses')) {
        $('#stci-ajax-feedback').text('❌ Error de conexión');
      }
    }).always(function() {
      $button.prop('disabled', false).text(originalText);
    });
  });

  // --- Forzar Pull - MODIFICADO con manejo de licencias y variaciones ---
  $(document).on('click', '#stci-force-pull', function(){
    var $button = $(this);
    var originalText = $button.text();
    
    $button.prop('disabled', true).text('Ejecutando...');
    showToolsFeedback('Forzando Pull con variaciones...');
    
    $.post(STCI.ajax, { 
      action:'stci_force_pull', 
      nonce:STCI.nonce 
    }, function(resp){
      if (resp && resp.success) {
        var message = resp.data && resp.data.message ? resp.data.message : 'OK';
        showToolsFeedback('✅ Pull ejecutado: ' + message, 'success');
        
        // NUEVO: Mostrar estadísticas de variaciones si están disponibles
        enhanceForcePullFeedback(resp);
      } else {
        showToolsFeedback('❌ ' + (resp && resp.data && resp.data.message ? resp.data.message : 'Error'), 'error');
      }
    }).fail(function(xhr) {
      if (!handleLicenseError(xhr, 'force_pull')) {
        showToolsFeedback('❌ Error de conexión', 'error');
      }
    }).always(function() {
      $button.prop('disabled', false).text(originalText);
    });
  });

  // --- Probar Push - MODIFICADO con manejo de licencias ---
  $(document).on('click', '#stci-test-push', function(){
    var $button = $(this);
    var originalText = $button.text();
    
    $button.prop('disabled', true).text('Probando...');
    showToolsFeedback('Probando Push...');
    
    $.post(STCI.ajax, { 
      action:'stci_test_push', 
      nonce:STCI.nonce 
    }, function(resp){
      if (resp && resp.success) {
        showToolsFeedback('✅ Test Push: ' + (resp.data && resp.data.message ? resp.data.message : 'OK'), 'success');
      } else {
        showToolsFeedback('❌ ' + (resp && resp.data && resp.data.message ? resp.data.message : 'Error'), 'error');
      }
    }).fail(function(xhr) {
      if (!handleLicenseError(xhr, 'test_push')) {
        showToolsFeedback('❌ Error de conexión', 'error');
      }
    }).always(function() {
      $button.prop('disabled', false).text(originalText);
    });
  });

  // --- Ver cola Push - MODIFICADO con manejo de licencias ---
  $(document).on('click', '#stci-view-queue', function(){
    var $button = $(this);
    var originalText = $button.text();
    
    $button.prop('disabled', true).text('Consultando...');
    showToolsFeedback('Consultando cola...');
    
    $.post(STCI.ajax, { 
      action:'stci_view_queue', 
      nonce:STCI.nonce 
    }, function(resp){
      if (resp && resp.success) {
        var data = resp.data || {};
        var msg = 'Cola Push: ' + (data.pending || 0) + ' pendientes, ' + 
                 (data.sending || 0) + ' enviando, ' + (data.failed || 0) + ' fallidos';
        showToolsFeedback('📊 ' + msg, 'info');
      } else {
        showToolsFeedback('❌ ' + (resp && resp.data && resp.data.message ? resp.data.message : 'Error'), 'error');
      }
    }).fail(function(xhr) {
      if (!handleLicenseError(xhr, 'view_queue')) {
        showToolsFeedback('❌ Error de conexión', 'error');
      }
    }).always(function() {
      $button.prop('disabled', false).text(originalText);
    });
  });

  // ==========================================================
  // NUEVAS FUNCIONES PARA VARIACIONES
  // ==========================================================

  // --- Contador de productos con SKU (incluyendo variaciones) ---
  $(document).on('click', '#stci-count-skus', function(){
    updateSkuCount();
  });

  function updateSkuCount() {
    var $btn = $('#stci-count-skus');
    var $count = $('#stci-sku-count');
    
    if ($btn.length === 0 || $count.length === 0) return; // Elementos no existen
    
    $btn.prop('disabled', true).text('Contando...');
    $count.text('Calculando...');
    
    $.post(STCI.ajax, {
      action: 'stci_count_products_with_sku',
      nonce: STCI.nonce
    }, function(response) {
      if (response.success) {
        var data = response.data;
        var totalText = data.total + ' productos';
        
        if (data.breakdown) {
          var details = [];
          if (data.breakdown.simple > 0) details.push(data.breakdown.simple + ' simples');
          if (data.breakdown.variable_parents > 0) details.push(data.breakdown.variable_parents + ' variables');
          if (data.breakdown.variations > 0) details.push(data.breakdown.variations + ' variaciones');
          
          if (details.length > 0) {
            totalText += ' (' + details.join(', ') + ')';
          }
        }
        
        $count.html(totalText);
      } else {
        var errorMsg = response.data && response.data.message ? response.data.message : 'Error al contar';
        $count.html('<span style="color: #d63638;">❌ ' + errorMsg + '</span>');
      }
    }).fail(function(xhr) {
      if (!handleLicenseError(xhr, 'count_products')) {
        $count.html('<span style="color: #d63638;">❌ Error de conexión</span>');
      }
    }).always(function() {
      $btn.prop('disabled', false).text('Actualizar Conteo');
    });
  }

  // --- Verificador de configuración ---
  $(document).on('click', '#stci-check-config', function(){
    var $btn = $(this);
    var $status = $('#stci-config-status');
    var originalText = $btn.text();
    
    if ($btn.length === 0 || $status.length === 0) return; // Elementos no existen
    
    $btn.prop('disabled', true).text('Verificando...');
    $status.html('<p>🔄 Verificando configuración...</p>');
    
    // Primero probar conexión
    $.post(STCI.ajax, {
      action: 'stci_test_connection',
      nonce: STCI.nonce
    }, function(response) {
      var statusHtml = '';
      
      if (response.success) {
        statusHtml += '<p>✅ <strong>API Key:</strong> Conexión exitosa</p>';
        
        // Luego verificar bodegas
        $.post(STCI.ajax, {
          action: 'stci_list_warehouses',
          nonce: STCI.nonce
        }, function(warehouseResponse) {
          if (warehouseResponse.success) {
            statusHtml += '<p>✅ <strong>Bodegas:</strong> ' + warehouseResponse.data.length + ' disponibles</p>';
          } else {
            statusHtml += '<p>⚠️ <strong>Bodegas:</strong> Error al obtener lista</p>';
          }
          
          statusHtml += '<p>✅ <strong>Funciones:</strong> Soporte para variaciones activo</p>';
          $status.html(statusHtml);
        }).fail(function(xhr) {
          if (!handleLicenseError(xhr, 'list_warehouses')) {
            statusHtml += '<p>❌ <strong>Bodegas:</strong> Error de conexión</p>';
            $status.html(statusHtml);
          }
        });
        
      } else {
        statusHtml += '<p>❌ <strong>API Key:</strong> ' + (response.data && response.data.message ? response.data.message : 'Error de conexión') + '</p>';
        statusHtml += '<p>⚠️ Configura tu API Key antes de usar las herramientas</p>';
        $status.html(statusHtml);
      }
    }).fail(function(xhr) {
      if (!handleLicenseError(xhr, 'test_connection')) {
        $status.html('<p>❌ <strong>Error:</strong> No se pudo verificar la configuración</p>');
      }
    }).always(function() {
      $btn.prop('disabled', false).text(originalText);
    });
  });

  // --- Mejorar feedback para pull con estadísticas de variaciones ---
  function enhanceForcePullFeedback(response) {
    if (response && response.success && response.data) {
      var stats = response.data.stats || {};
      var summary = response.data.summary || {};
      var hasVariations = response.data.has_variations || false;
      
      var additionalMessage = '';
      
      // Si hay variaciones, mostrar información adicional
      if (hasVariations && stats.variations > 0) {
        additionalMessage += '\n🔗 Se procesaron ' + stats.variations + ' variaciones individuales.';
      }
      
      // Mostrar errores si los hay
      if (stats.errors > 0) {
        additionalMessage += '\n⚠️ ' + stats.errors + ' productos tuvieron errores.';
      }
      
      // Mostrar duración si es significativa
      if (summary && summary.duration_seconds > 30) {
        var minutes = Math.floor(summary.duration_seconds / 60);
        var seconds = summary.duration_seconds % 60;
        if (minutes > 0) {
          additionalMessage += '\n⏱️ Duración: ' + minutes + 'm ' + seconds + 's';
        }
      }
      
      if (additionalMessage) {
        setTimeout(function() {
          showToolsFeedback('📈 Detalles adicionales:' + additionalMessage, 'info');
        }, 2000);
      }
      
      // Actualizar conteo si existe
      setTimeout(function() {
        if ($('#stci-sku-count').length > 0) {
          updateSkuCount();
        }
      }, 1000);
    }
  }

  // --- Función helper para mostrar feedback ---
  function showToolsFeedback(message, type) {
    var $feedback = $('#stci-tools-feedback');
    if ($feedback.length === 0) {
      // Crear el div si no existe
      $('#tab-tools').append('<div id="stci-tools-feedback" style="margin-top:15px; padding:10px; background:#f0f0f0; border-radius:4px; font-weight:600;"></div>');
      $feedback = $('#stci-tools-feedback');
    }
    $feedback.removeClass('success error info').addClass(type || 'info');
    $feedback.text(message).show();
    
    // Auto-ocultar después de 5 segundos
    setTimeout(function() {
      $feedback.fadeOut();
    }, 5000);
  }

  // ==========================================================
  // MEJORAS PARA INTEGRACIÓN CON SISTEMA EXISTENTE
  // ==========================================================

  // Cargar conteo inicial cuando se carga la pestaña de herramientas
  function loadToolsTabInitialData() {
    // Solo cargar si estamos en la pestaña de herramientas
    if ($('#tab-tools').hasClass('active') && $('#stci-sku-count').length > 0) {
      setTimeout(updateSkuCount, 500);
    }
  }

  // NUEVO: Manejar enlaces dinámicos a pestañas
  $(document).on('click', 'a[href^="#"]:not(.nav-tab)', function(e) {
    var target = $(this).attr('href').substring(1);
    if ($('#tab-' + target).length) {
      e.preventDefault();
      activate(target);
    }
  });

  // NUEVO: Validación de formulario antes de enviar
  $('#stci-form').on('submit', function(e) {
    var apiKey = $('input[name="stci_settings[api_key]"]').val().trim();
    var pullEnabled = $('input[name="stci_settings[pull][enabled]"]').is(':checked');
    var pushEnabled = $('input[name="stci_settings[push][enabled]"]').is(':checked');
    
    if (pullEnabled && !apiKey) {
      e.preventDefault();
      alert('API Key es requerida para activar la sincronización Pull');
      activate('general');
      $('input[name="stci_settings[api_key]"]').focus();
      return false;
    }
    
    if (pushEnabled) {
      var primaryWarehouse = $('select[name="stci_settings[warehouse_primary]"]').val();
      if (!primaryWarehouse) {
        e.preventDefault();
        alert('Selecciona una bodega principal para activar Push');
        activate('warehouses');
        $('select[name="stci_settings[warehouse_primary]"]').focus();
        return false;
      }
    }
  });

  // NUEVO: Auto-guardar feedback visual
  var saveTimeout;
  $('#stci-form input, #stci-form select, #stci-form textarea').on('change', function() {
    clearTimeout(saveTimeout);
    $('#stci-ajax-feedback').text('⚠️ Hay cambios sin guardar').css('color', '#d63638');
    
    saveTimeout = setTimeout(function() {
      $('#stci-ajax-feedback').text('');
    }, 5000);
  });

  // Limpiar feedback al guardar
  $('#stci-form').on('submit', function() {
    $('#stci-ajax-feedback').text('');
  });

  // ==========================================================
  // INICIALIZACIÓN Y EVENTOS FINALES
  // ==========================================================

  // Inicialización cuando el documento está listo
  $(document).ready(function() {
    // Cargar conteo inicial si estamos en herramientas
    setTimeout(function() {
      if ($('#tab-tools').hasClass('active') || window.location.hash === '#tools') {
        loadToolsTabInitialData();
      }
    }, 1000);
  });

  // Event listener para cambios de pestaña que funciona con el sistema existente
  $(document).on('click', '.nav-tab[data-tab="tools"]', function() {
    setTimeout(loadToolsTabInitialData, 300);
  });

})(jQuery);