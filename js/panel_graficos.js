// local/mai/js/panel_graficos.js
// Panel por categoría seleccionada (nivel 1–4) - toma cursos directos + descendientes por path
// Sin AMD

(function($){

  if (typeof $ === 'undefined') {
    console.error('MAI panel: jQuery no disponible.');
    return;
  }

  var CFG = window.MAI_PANEL_PROGRAM || {};
  var ajaxUrl   = CFG.ajaxurl   || ((typeof M !== 'undefined' && M.cfg) ? (M.cfg.wwwroot + '/local/mai/panel/ajax.php') : '');
  var exportUrl = CFG.exporturl || ((typeof M !== 'undefined' && M.cfg) ? (M.cfg.wwwroot + '/local/mai/panel/export.php') : '');
  var sesskey   = CFG.sesskey   || ((typeof M !== 'undefined' && M.cfg) ? M.cfg.sesskey : '');

  // Charts
  var chartPulse = null;
  var chartDistribution = null;
  var chartTermStatus = null;
  var chartScatterTerms = null;
  var chartTermProgress = null;
  var chartCourseRisk = null;

  // Data
  var currentProgramData = null;
  var detailDT = null;
  var termsDT = null;

  // Modal navigation
  var modalStack = []; // {title, desc, renderFn}

  // Colors (alineados a tu branding MAI)
  var COLOR_ACTIVE = '#22c55e';
  var COLOR_INACTIVE = '#eab308';
  var COLOR_NEVER = '#ef4444';
  var COLOR_MAROON = '#8C253E';
  var COLOR_ORANGE = '#FF7000';

  // -----------------------
  // Helpers UI
  // -----------------------
  function setStatus(msg){ $('#mai-prog-status').text(msg); }
  function hint(msg){ $('#mai-prog-hint').text(msg || ''); }

  function num(n){
    n = Number(n);
    if (!isFinite(n)) n = 0;
    return n.toLocaleString('es-MX');
  }
  function pct(n){
    n = Number(n);
    if (!isFinite(n)) n = 0;
    return n.toFixed(1) + '%';
  }
  function avg(n){
    n = Number(n);
    if (!isFinite(n)) n = 0;
    return n.toFixed(2);
  }

  function resetSelect($el, placeholder){
    $el.empty().append($('<option>', {value: 0, text: placeholder}));
    $el.prop('disabled', true);
  }
  function fillSelect($el, items, placeholder){
    resetSelect($el, placeholder);
    if (!items || !items.length) return;
    items.forEach(function(it){
      $el.append($('<option>', {value: it.id, text: it.name}));
    });
    $el.prop('disabled', false);
  }

  function getDateFrom(){ return $('#mai-filter-from').val() || ''; }
  function getDateTo(){ return $('#mai-filter-to').val() || ''; }

  function safeText(s){
    return (String(s || '')).replace(/\s+/g, ' ').trim();
  }

  function getScopeCategoryId(){
    var programid = Number($('#mai-filter-program').val() || 0);
    var cat2id    = Number($('#mai-filter-cat2').val() || 0);
    var cat1id    = Number($('#mai-filter-cat1').val() || 0);

    if (programid > 0) return programid;
    if (cat2id > 0) return cat2id;
    if (cat1id > 0) return cat1id;
    return 0;
  }

  function getScopeCategoryName(){
    var $program = $('#mai-filter-program');
    var $cat2    = $('#mai-filter-cat2');
    var $cat1    = $('#mai-filter-cat1');

    var programid = Number($program.val() || 0);
    var cat2id    = Number($cat2.val() || 0);
    var cat1id    = Number($cat1.val() || 0);

    if (programid > 0) return ($program.find('option:selected').text() || 'Categoría');
    if (cat2id > 0) return ($cat2.find('option:selected').text() || 'Categoría');
    if (cat1id > 0) return ($cat1.find('option:selected').text() || 'Categoría');
    return '';
  }

  // -----------------------
  // Export (SERVIDOR) - sin pdfMake
  // -----------------------
  function buildExportUrl(format){
    var base = (exportUrl || '').trim();
    if (!base) return '';

    var catid = getScopeCategoryId();
    if (!catid) return '';

    var params = [
      'format=' + encodeURIComponent(format),
      'categoryid=' + encodeURIComponent(catid),
      'datefrom=' + encodeURIComponent(getDateFrom() || ''),
      'dateto=' + encodeURIComponent(getDateTo() || ''),
      'sesskey=' + encodeURIComponent(sesskey || '')
    ].join('&');

    return base + (base.indexOf('?') === -1 ? '?' : '&') + params;
  }

  function downloadExport(format){
    var catid = getScopeCategoryId();
    if (!catid) {
      alert('Selecciona una categoría para exportar.');
      return;
    }

    var url = buildExportUrl(format);
    if (!url) {
      alert('No se pudo construir la URL de exportación.');
      return;
    }

    // Descarga directa (servidor)
    window.location.href = url;
  }

  // -----------------------
  // Loaders de categorías
  // -----------------------
  function loadTopCategories(){
    var $cat1 = $('#mai-filter-cat1');
    var $cat2 = $('#mai-filter-cat2');
    var $prog = $('#mai-filter-program');

    resetSelect($cat1, 'Selecciona una categoría...');
    resetSelect($cat2, 'Selecciona un nivel...');
    resetSelect($prog, 'Selecciona un programa académico...');

    $.ajax({
      method: 'GET',
      url: ajaxUrl,
      dataType: 'json',
      data: { action: 'topcategories', sesskey: sesskey }
    }).done(function(resp){
      if (!resp || !resp.success || !resp.categories) {
        hint('No se pudieron cargar categorías raíz.');
        return;
      }
      fillSelect($cat1, resp.categories, 'Selecciona una categoría...');
      hint('Selecciona una categoría (cualquier nivel) para visualizar métricas.');
    }).fail(function(){
      hint('Error al cargar categorías raíz.');
    });
  }

  function loadSubcategories(parentid, $target, placeholder){
    resetSelect($target, placeholder);
    if (!parentid || parentid === '0') return;

    $.ajax({
      method: 'GET',
      url: ajaxUrl,
      dataType: 'json',
      data: { action: 'subcategories', parentid: parentid, sesskey: sesskey }
    }).done(function(resp){
      if (!resp || !resp.success || !resp.categories) return;
      fillSelect($target, resp.categories, placeholder);
    });
  }

  // -----------------------
  // KPI render
  // -----------------------
  function clearKPIs(){
    $('#k-enrolled,#k-active,#k-inactive,#k-never,#k-retention,#k-participation,#k-avgprogress,#k-coursescount,#k-riskcount').text('-');
  }

  function renderKPIs(t){
    t = t || {};
    $('#k-enrolled').text(num(t.enrolled));
    $('#k-active').text(num(t.active));
    $('#k-inactive').text(num(t.inactive));
    $('#k-never').text(num(t.never));
    $('#k-retention').text(pct(t.retention));
    $('#k-participation').text(pct(t.participation));
    $('#k-avgprogress').text(pct(t.avgprogress));
    $('#k-coursescount').text(num(t.coursescount));
    $('#k-riskcount').text(num(t.riskcount));
  }

  // -----------------------
  // ApexCharts base options
  // -----------------------
  function chartToolbar(){
    return {
      show: true,
      tools: {
        download: true,
        selection: false,
        zoom: false,
        zoomin: false,
        zoomout: false,
        pan: false,
        reset: false
      }
    };
  }

  // -----------------------
  // Charts
  // -----------------------
  function renderPulse(retention, participation, progress){
    var el = document.getElementById('chart-pulse');
    if (!el || typeof ApexCharts === 'undefined') return;

    retention = Number(retention); if (!isFinite(retention)) retention = 0;
    participation = Number(participation); if (!isFinite(participation)) participation = 0;
    progress = Number(progress); if (!isFinite(progress)) progress = 0;

    var options = {
      chart: { type: 'radialBar', height: 300, toolbar: chartToolbar() },
      series: [retention, participation, progress],
      labels: ['Retención', 'Participación', 'Progreso'],
      colors: [COLOR_MAROON, COLOR_ORANGE, COLOR_ACTIVE],
      plotOptions: {
        radialBar: {
          hollow: { size: '28%' },
          dataLabels: {
            name: { fontSize: '12px' },
            value: { fontSize: '16px', fontWeight: 700, formatter: function(v){ return Number(v||0).toFixed(1)+'%'; } },
            total: {
              show: true,
              label: 'Índice',
              formatter: function(w){
                var s = w.globals.seriesTotals || [];
                if (!s.length) return '0%';
                var avg = (Number(s[0]||0) + Number(s[1]||0) + Number(s[2]||0)) / 3;
                return (isFinite(avg) ? avg : 0).toFixed(1)+'%';
              }
            }
          }
        }
      },
      stroke: { lineCap: 'round' }
    };

    if (chartPulse) {
      chartPulse.updateOptions(options, true, true);
      chartPulse.updateSeries(options.series);
    } else {
      chartPulse = new ApexCharts(el, options);
      chartPulse.render();
    }
  }

  function renderDistribution(active, inactive, never){
    var el = document.getElementById('chart-distribution');
    if (!el || typeof ApexCharts === 'undefined') return;

    active = Number(active); if (!isFinite(active)) active = 0;
    inactive = Number(inactive); if (!isFinite(inactive)) inactive = 0;
    never = Number(never); if (!isFinite(never)) never = 0;

    var total = active + inactive + never;
    if (!isFinite(total) || total < 0) total = 0;

    var options = {
      chart: { type: 'donut', height: 280, toolbar: chartToolbar() },
      series: [active, inactive, never],
      labels: ['Activos', 'Inactivos', 'Nunca ingresaron'],
      colors: [COLOR_ACTIVE, COLOR_INACTIVE, COLOR_NEVER],
      legend: { position: 'bottom' },
      dataLabels: {
        enabled: true,
        formatter: function(val, opts){
          var count = opts.w.config.series[opts.seriesIndex] || 0;
          if (!total) return '0';
          var p = (count * 100 / total);
          return num(count) + ' (' + (isFinite(p) ? p : 0).toFixed(1) + '%)';
        }
      },
      plotOptions: { pie: { donut: { size: '68%' } } }
    };

    if (chartDistribution) {
      chartDistribution.updateOptions(options, true, true);
      chartDistribution.updateSeries(options.series);
    } else {
      chartDistribution = new ApexCharts(el, options);
      chartDistribution.render();
    }
  }

  function renderTermStatus(labels, active, inactive, never){
    var el = document.getElementById('chart-term-status');
    if (!el || typeof ApexCharts === 'undefined') return;

    var options = {
      chart: { type: 'bar', stacked: true, height: 300, toolbar: chartToolbar() },
      series: [
        { name: 'Activos', data: active || [] },
        { name: 'Inactivos', data: inactive || [] },
        { name: 'Nunca', data: never || [] }
      ],
      xaxis: { categories: labels || [] },
      colors: [COLOR_ACTIVE, COLOR_INACTIVE, COLOR_NEVER],
      plotOptions: { bar: { borderRadius: 6, columnWidth: '55%' } },
      dataLabels: { enabled: false },
      legend: { position: 'top' },
      grid: { strokeDashArray: 4 }
    };

    if (chartTermStatus) {
      chartTermStatus.updateOptions({ xaxis: options.xaxis, colors: options.colors }, true, true);
      chartTermStatus.updateSeries(options.series);
    } else {
      chartTermStatus = new ApexCharts(el, options);
      chartTermStatus.render();
    }
  }

  function renderScatterTerms(points){
    var el = document.getElementById('chart-scatter-terms');
    if (!el || typeof ApexCharts === 'undefined') return;

    points = points || [];

    var seriesData = points.map(function(p){
      return {
        x: Number(p.x) || 0,
        y: Number(p.y) || 0,
        z: Number(p.z) || 0,
        termid: p.termid,
        termname: p.termname,
        retention: p.retention,
        coursescount: p.coursescount
      };
    });

    var options = {
      chart: { type: 'bubble', height: 300, toolbar: chartToolbar() },
      series: [{ name: 'Subcategorías', data: seriesData }],
      colors: [COLOR_ORANGE],
      xaxis: {
        min: 0, max: 100,
        title: { text: 'Participación %' },
        labels: { formatter: function(v){ return Number(v||0).toFixed(0)+'%'; } }
      },
      yaxis: {
        min: 0, max: 100,
        title: { text: 'Progreso %' },
        labels: { formatter: function(v){ return Number(v||0).toFixed(0)+'%'; } }
      },
      tooltip: {
        custom: function(ctx){
          var w = ctx.w;
          var seriesIndex = ctx.seriesIndex;
          var dataPointIndex = ctx.dataPointIndex;
          var d = (w && w.config && w.config.series && w.config.series[seriesIndex] && w.config.series[seriesIndex].data)
            ? (w.config.series[seriesIndex].data[dataPointIndex] || {})
            : {};
          var t = d.termname || '';
          var part = Number(d.x||0).toFixed(1);
          var prog = Number(d.y||0).toFixed(1);
          var enr = num(d.z||0);
          var ret = Number(d.retention||0).toFixed(1);
          var cc = num(d.coursescount||0);
          return (
            '<div style="padding:8px 10px;">' +
              '<div style="font-weight:700; margin-bottom:4px;">'+ t +'</div>' +
              '<div>Participación: <b>'+ part +'%</b></div>' +
              '<div>Progreso: <b>'+ prog +'%</b></div>' +
              '<div>Retención: <b>'+ ret +'%</b></div>' +
              '<div>Inscritos: <b>'+ enr +'</b></div>' +
              '<div>Cursos: <b>'+ cc +'</b></div>' +
            '</div>'
          );
        }
      },
      grid: { strokeDashArray: 4 }
    };

    if (chartScatterTerms) {
      chartScatterTerms.updateOptions(options, true, true);
      chartScatterTerms.updateSeries(options.series);
    } else {
      chartScatterTerms = new ApexCharts(el, options);
      chartScatterTerms.render();
    }
  }

  function renderTermProgress(labels, values){
    var el = document.getElementById('chart-term-progress');
    if (!el || typeof ApexCharts === 'undefined') return;

    values = (values || []).map(function(v){
      v = Number(v);
      return isFinite(v) ? v : 0;
    });

    var options = {
      chart: { type: 'bar', height: 300, toolbar: chartToolbar() },
      series: [{ name: 'Progreso (%)', data: values }],
      xaxis: { categories: labels || [], labels: { rotate: -35 } },
      yaxis: { max: 100, labels: { formatter: function(v){ return Number(v||0).toFixed(0)+'%'; } } },
      colors: [COLOR_MAROON],
      plotOptions: { bar: { borderRadius: 6, columnWidth: '48%', dataLabels: { position: 'top' } } },
      dataLabels: {
        enabled: true,
        formatter: function(v){ return Number(v||0).toFixed(1)+'%'; },
        style: { fontSize: '10px' }
      },
      grid: { strokeDashArray: 4 }
    };

    if (chartTermProgress) {
      chartTermProgress.updateOptions(options, true, true);
      chartTermProgress.updateSeries(options.series);
    } else {
      chartTermProgress = new ApexCharts(el, options);
      chartTermProgress.render();
    }
  }

  function renderCourseRisk(items){
    var el = document.getElementById('chart-course-risk');
    if (!el || typeof ApexCharts === 'undefined') return;

    items = items || [];
    var labels = items.map(function(i){ return i.coursename || ''; });
    var values = items.map(function(i){
      var v = Number(i.risk);
      return isFinite(v) ? v : 0;
    });

    var options = {
      chart: { type: 'bar', height: 320, toolbar: chartToolbar() },
      series: [{ name: 'Score de riesgo', data: values }],
      xaxis: { categories: labels, labels: { trim: true, maxHeight: 120 } },
      plotOptions: { bar: { horizontal: true, borderRadius: 6, barHeight: '62%' } },
      colors: [COLOR_ORANGE],
      dataLabels: { enabled: true, formatter: function(v){ return Number(v||0).toFixed(1); }, style: { fontSize: '10px' } },
      tooltip: { y: { formatter: function(v){ return 'Riesgo: ' + Number(v||0).toFixed(2); } } },
      grid: { strokeDashArray: 4 }
    };

    if (chartCourseRisk) {
      chartCourseRisk.updateOptions(options, true, true);
      chartCourseRisk.updateSeries(options.series);
    } else {
      chartCourseRisk = new ApexCharts(el, options);
      chartCourseRisk.render();
    }
  }

  // -----------------------
  // Tabla principal (EXPORT SERVIDOR: Excel + CSV + PDF)
  // -----------------------
  function renderTermsTable(rows){
    rows = rows || [];

    // Guardamos números como números para ordenar bien.
    var data = rows.map(function(r){
      return {
        termname: safeText(r.termname || ''),
        coursescount: Number(r.coursescount || 0) || 0,
        enrolled: Number(r.enrolled || 0) || 0,
        active: Number(r.active || 0) || 0,
        inactive: Number(r.inactive || 0) || 0,
        never: Number(r.never || 0) || 0,
        retention: Number(r.retention || 0) || 0,
        participation: Number(r.participation || 0) || 0,
        avgprogress: Number(r.avgprogress || 0) || 0,
        fullratio: Number(r.fullratio || 0) || 0,
        activities_total: Number(r.activities_total || 0) || 0,
        activities_completed: Number(r.activities_completed || 0) || 0
      };
    });

    var $table = $('#mai-terms-table');

    if (!$.fn.DataTable) return;

    // Si ya existe, actualiza.
    if ($.fn.dataTable.isDataTable('#mai-terms-table')) {
      termsDT = $table.DataTable();
      termsDT.clear();
      termsDT.rows.add(data).draw();
      return;
    }

    termsDT = $table.DataTable({
      data: data,
      responsive: true,
      columns: [
        { data: 'termname', title: 'Subcategoría' },
        { data: 'coursescount', title: 'Cursos', className: 'text-right', render: function(d){ return num(d); } },
        { data: 'enrolled', title: 'Inscritos', className: 'text-right', render: function(d){ return num(d); } },
        { data: 'active', title: 'Activos', className: 'text-right', render: function(d){ return num(d); } },
        { data: 'inactive', title: 'Inactivos', className: 'text-right', render: function(d){ return num(d); } },
        { data: 'never', title: 'Nunca', className: 'text-right', render: function(d){ return num(d); } },
        { data: 'retention', title: 'Retención %', className: 'text-right', render: function(d){ return pct(d); } },
        { data: 'participation', title: 'Participación %', className: 'text-right', render: function(d){ return pct(d); } },
        { data: 'avgprogress', title: 'Progreso %', className: 'text-right', render: function(d){ return pct(d); } },
        { data: 'fullratio', title: '% Finalizan todo', className: 'text-right', render: function(d){ return pct(d); } },
        { data: 'activities_total', title: 'Act. total', className: 'text-right', render: function(d){ return num(d); } },
        { data: 'activities_completed', title: 'Act. completadas', className: 'text-right', render: function(d){ return num(d); } }
      ],
      paging: true,
      searching: true,
      ordering: true,
      order: [[0, 'asc']],
      dom: 'Bfrtip',
      buttons: [
        {
          text: 'Excel',
          action: function(){ downloadExport('excel'); }
        },
        {
          text: 'CSV',
          action: function(){ downloadExport('csv'); }
        },
        {
          text: 'PDF',
          action: function(){ downloadExport('pdf'); }
        }
      ],
      language: {
        emptyTable: 'Sin datos disponibles',
        search: 'Buscar:',
        lengthMenu: 'Mostrar _MENU_',
        info: 'Mostrando _START_ a _END_ de _TOTAL_',
        paginate: { next: 'Siguiente', previous: 'Anterior' }
      }
    });
  }

  // -----------------------
  // Modal system
  // -----------------------
  function modalSetBackVisible(isVisible){
    var $b = $('#mai-modal-back');
    if (isVisible) $b.addClass('visible');
    else $b.removeClass('visible');
  }

  function modalOpen(){
    $('#mai-modal-backdrop').addClass('mai-modal-visible');
    $('#mai-modal').addClass('mai-modal-visible');
  }

  function modalClose(){
    modalStack = [];
    modalSetBackVisible(false);
    destroyDetailDT();
    $('#mai-modal-title').text('');
    $('#mai-modal-desc').text('');
    $('#mai-modal-tools').empty();
    $('#mai-detail-table thead').empty();
    $('#mai-detail-table tbody').empty();

    $('#mai-modal-backdrop').removeClass('mai-modal-visible');
    $('#mai-modal').removeClass('mai-modal-visible');
  }

  function destroyDetailDT(){
    if ($.fn.DataTable && detailDT) {
      detailDT.destroy();
      detailDT = null;
    }
  }

  function modalRenderTable(columns, rows, order){
    var $table = $('#mai-detail-table');
    destroyDetailDT();

    $table.find('thead').empty();
    $table.find('tbody').empty();

    var ths = '<tr>';
    columns.forEach(function(c){ ths += '<th>' + (c.title || '') + '</th>'; });
    ths += '</tr>';
    $table.find('thead').html(ths);

    detailDT = $table.DataTable({
      data: rows,
      responsive: true,
      columns: columns,
      paging: true,
      searching: true,
      ordering: true,
      order: order || [[0,'asc']],
      dom: '<"mai-dt-top"f>rt<"mai-dt-bottom"ip>',
      language: {
        emptyTable: 'Sin datos disponibles',
        search: 'Buscar:',
        lengthMenu: 'Mostrar _MENU_',
        info: 'Mostrando _START_ a _END_ de _TOTAL_',
        paginate: { next: 'Siguiente', previous: 'Anterior' }
      }
    });
  }

  function pushView(title, desc, renderFn){
    modalStack.push({ title: title, desc: desc, renderFn: renderFn });
    modalSetBackVisible(modalStack.length > 1);
    renderFn();
    modalOpen();
  }

  function popView(){
    if (modalStack.length <= 1) return;
    modalStack.pop();
    var last = modalStack[modalStack.length - 1];
    modalSetBackVisible(modalStack.length > 1);
    if (last && typeof last.renderFn === 'function') last.renderFn();
  }

  function setModalHeader(title, desc){
    $('#mai-modal-title').text(title || '');
    $('#mai-modal-desc').text(desc || '');
  }

  function setModalTools(html){
    $('#mai-modal-tools').html(html || '');
  }

  // -----------------------
  // Detail views (sin cambios funcionales)
  // -----------------------
  function openDetail(type){
    if (!currentProgramData) {
      alert('Selecciona primero una categoría.');
      return;
    }

    var t = currentProgramData.totals || {};
    var ch = currentProgramData.charts || {};
    var table = currentProgramData.table || [];

    if (type === 'pulse') {
      pushView('Desempeño General','Vista del estado general.',function(){
        setModalHeader('Desempeño General', 'Retención, participación y progreso promedio del alcance seleccionado.');
        setModalTools('');

        var rows = [
          ['Retención', pct(t.retention), 'Activos / Inscritos'],
          ['Participación', pct(t.participation), 'Ingresaron al menos una vez'],
          ['Progreso promedio', pct(t.avgprogress), 'Con finalización habilitada'],
          ['Prom. actividades completadas', avg(t.avgcompleted), 'Por alumno'],
          ['Cursos visibles', num(t.coursescount), 'Alcance del scope'],
          ['Cursos en riesgo', num(t.riskcount), 'Punto de alerta']
        ];

        modalRenderTable(
          [{ title: 'Indicador' },{ title: 'Valor', className: 'text-right' },{ title: 'Lectura' }],
          rows,
          [[0,'asc']]
        );
      });
      return;
    }

    if (type === 'distribution') {
      pushView('Distribución de estatus','Composición del alumnado por nivel de actividad.',function(){
        setModalHeader('Distribución de estatus', 'Resumen cuantitativo del estado del alumnado.');
        setModalTools('');

        var total = Number(t.enrolled || 0) || 0;
        var rows = [
          ['Activos', num(t.active), total ? pct((t.active/total)*100) : '0.0%', 'Ingresaron y completaron algo'],
          ['Inactivos', num(t.inactive), total ? pct((t.inactive/total)*100) : '0.0%', 'Ingresaron sin completar nada'],
          ['Nunca ingresaron', num(t.never), total ? pct((t.never/total)*100) : '0.0%', 'No registran acceso']
        ];

        modalRenderTable(
          [{ title: 'Estatus' },{ title: 'Usuarios', className: 'text-right' },{ title: '% del total', className: 'text-right' },{ title: 'Interpretación' }],
          rows,
          [[1,'desc']]
        );
      });
      return;
    }

    if (type === 'term_status') {
      pushView('Estado por subcategoría','Comparación de estatus por agrupación.',function(){
        setModalHeader('Estado por subcategoría', 'Ubica subcategorías donde los alumnos participan poco.');
        setModalTools('');

        var rows = table.map(function(r){
          return [
            r.termname,
            num(r.coursescount || 0),
            num(r.enrolled),
            num(r.active),
            num(r.inactive),
            num(r.never),
            pct(r.retention),
            pct(r.participation)
          ];
        });

        modalRenderTable(
          [{ title: 'Subcategoría' },{ title: 'Cursos', className: 'text-right' },{ title: 'Inscritos', className: 'text-right' },{ title: 'Activos', className: 'text-right' },{ title: 'Inactivos', className: 'text-right' },{ title: 'Nunca', className: 'text-right' },{ title: 'Retención %', className: 'text-right' },{ title: 'Participación %', className: 'text-right' }],
          rows,
          [[0,'asc']]
        );
      });
      return;
    }

    if (type === 'scatter_terms') {
      pushView('Desempeño por subcategoría','Análisis en cuadrantes: participación vs progreso.',function(){
        setModalHeader('Desempeño por subcategoría', 'Ubica subcategorías con buena asistencia pero bajo avance (o viceversa).');
        setModalTools('');

        var rows = table.map(function(r){
          var quadrant = '';
          var part = Number(r.participation || 0);
          var prog = Number(r.avgprogress || 0);

          if (part >= 60 && prog >= 60) quadrant = 'Salud alta';
          else if (part >= 60 && prog < 60) quadrant = 'Actividad sin avance';
          else if (part < 60 && prog >= 60) quadrant = 'Avance de minoría';
          else quadrant = 'Riesgo académico';

          return [
            r.termname,
            num(r.coursescount || 0),
            num(r.enrolled),
            pct(r.participation),
            pct(r.avgprogress),
            pct(r.retention),
            quadrant
          ];
        });

        modalRenderTable(
          [{ title: 'Subcategoría' },{ title: 'Cursos', className: 'text-right' },{ title: 'Inscritos', className: 'text-right' },{ title: 'Participación %', className: 'text-right' },{ title: 'Progreso %', className: 'text-right' },{ title: 'Retención %', className: 'text-right' },{ title: 'Lectura' }],
          rows,
          [[3,'desc']]
        );
      });
      return;
    }

    if (type === 'course_risk') {
      pushView('Cursos en riesgo','Lista priorizada para intervención.',function(){
        setModalHeader('Cursos en riesgo', 'Ranking basado en bajo progreso y baja retención.');
        setModalTools('');

        var rows = (ch.course_risk && ch.course_risk.items ? ch.course_risk.items : []).map(function(c){
          var actionBtn = '<button type="button" class="mai-row-btn primary mai-course-activities-btn" ' +
                          'data-courseid="'+c.courseid+'" data-coursename="'+(c.coursename||'')+'">Actividades</button>';

          return [
            c.termname || '',
            c.coursename || '',
            num(c.enrolled || 0),
            pct(c.retention || 0),
            pct(c.participation || 0),
            pct(c.progress || 0),
            num(c.activities_total || 0),
            num(c.usersfull || 0),
            num(c.usersnotfull || 0),
            (Number(c.risk||0).toFixed(2)),
            actionBtn
          ];
        });

        modalRenderTable(
          [{ title: 'Subcategoría' },{ title: 'Curso' },{ title: 'Inscritos', className: 'text-right' },{ title: 'Retención %', className: 'text-right' },{ title: 'Participación %', className: 'text-right' },{ title: 'Progreso %', className: 'text-right' },{ title: 'Act. total', className: 'text-right' },{ title: 'Finalizan todo', className: 'text-right' },{ title: 'Pendientes', className: 'text-right' },{ title: 'Nivel de riesgo:', className: 'text-right' },{ title: 'Acciones', orderable:false, searchable:false }],
          rows,
          [[9,'desc']]
        );
      });
      return;
    }

    if (type === 'term_progress') {
      pushView('Progreso por subcategoría','Drill-down por cursos y actividades.',function(){
        renderTermSummaryForModal(table);
      });
      return;
    }
  }

  function renderTermSummaryForModal(table){
    setModalHeader('Progreso por subcategoría', 'Resumen por subcategoría. Usa "Ver cursos" para profundizar.');
    setModalTools('');

    var rows = table.map(function(r){
      var btn = '<button type="button" class="mai-row-btn primary mai-term-courses-btn" ' +
                'data-termid="'+(r.termid||0)+'" data-termname="'+(r.termname||'')+'">Ver cursos</button>';

      return [
        r.termname || '',
        num(r.coursescount || 0),
        num(r.enrolled || 0),
        pct(r.avgprogress || 0),
        pct(r.fullratio || 0),
        pct(r.retention || 0),
        btn
      ];
    });

    modalRenderTable(
      [{ title: 'Subcategoría' },{ title: 'Cursos', className:'text-right' },{ title: 'Inscritos', className:'text-right' },{ title: 'Progreso %', className:'text-right' },{ title: '% Finalizan todo', className:'text-right' },{ title: 'Retención %', className:'text-right' },{ title: 'Acciones', orderable:false, searchable:false }],
      rows,
      [[0,'asc']]
    );
  }

  function renderCoursesForTerm(termid, termname){
    var courses = (currentProgramData.details && currentProgramData.details.courses) ? currentProgramData.details.courses : [];

    var rows = [];
    courses.forEach(function(c){
      if (Number(c.termid) === Number(termid)) {
        var btnActs = '<button type="button" class="mai-row-btn primary mai-course-activities-btn" ' +
          'data-courseid="'+c.courseid+'" data-coursename="'+(c.coursename||'')+'">Actividades</button>';

        rows.push([
          c.coursename || '',
          num(c.enrolled || 0),
          num(c.active || 0),
          num(c.inactive || 0),
          num(c.never || 0),
          pct(c.retention || 0),
          pct(c.participation || 0),
          pct(c.progress || 0),
          num(c.activities_total || 0),
          num(c.usersfull || 0),
          num(c.usersnotfull || 0),
          btnActs
        ]);
      }
    });

    setModalHeader('Cursos de ' + termname, 'Lectura por curso: estatus, progreso y finalización total.');
    setModalTools('<button type="button" class="mai-mini-btn" id="mai-modal-back-to-terms">Regresar</button>');

    modalRenderTable(
      [{ title: 'Curso' },{ title: 'Inscritos', className:'text-right' },{ title: 'Activos', className:'text-right' },{ title: 'Inactivos', className:'text-right' },{ title: 'Nunca', className:'text-right' },{ title: 'Retención %', className:'text-right' },{ title: 'Participación %', className:'text-right' },{ title: 'Progreso %', className:'text-right' },{ title: 'Act. total', className:'text-right' },{ title: 'Finalizan todo', className:'text-right' },{ title: 'Pendientes', className:'text-right' },{ title: 'Acciones', orderable:false, searchable:false }],
      rows,
      [[0,'asc']]
    );
  }

  function renderActivitiesForCourse(courseid, coursename){
    setModalHeader('Actividades de ' + coursename, 'Completados vs pendientes por actividad (Con finalización habilitada).');
    setModalTools('<span class="mai-mini-btn">Cargando actividades...</span>');

    $.ajax({
      method: 'GET',
      url: ajaxUrl,
      dataType: 'json',
      data: {
        action: 'courseactivities',
        sesskey: sesskey,
        courseid: courseid,
        datefrom: getDateFrom(),
        dateto: getDateTo()
      }
    }).done(function(resp){
      if (!resp || !resp.success || !resp.data) {
        setModalTools('<span class="mai-mini-btn">No se pudo obtener el detalle.</span>');
        return;
      }

      var d = resp.data;
      var acts = d.activities || [];

      setModalHeader('Actividades de ' + (d.coursename || coursename), 'Ordenadas desde menor tasa de finalización para detectar la causa raíz.');
      setModalTools(
        '<button type="button" class="mai-mini-btn" id="mai-modal-back-to-courses">Regresar</button>' +
        '<span class="mai-mini-btn">Inscritos: '+ num(d.enrolled || 0) +'</span>'
      );

      var rows = acts.map(function(a){
        return [
          a.name || '',
          (a.type || ''),
          num(a.completed || 0),
          num(a.pending || 0),
          pct(a.completionrate || 0)
        ];
      });

      modalRenderTable(
        [{ title: 'Actividad' },{ title: 'Tipo' },{ title: 'Completaron', className:'text-right' },{ title: 'Pendientes', className:'text-right' },{ title: 'Finalización %', className:'text-right' }],
        rows,
        [[4,'asc']]
      );

    }).fail(function(){
      setModalTools('<span class="mai-mini-btn">Error de comunicación AJAX.</span>');
    });
  }

  // -----------------------
  // Load scope data
  // -----------------------
  function resetVisuals(){
    clearKPIs();
    renderPulse(0,0,0);
    renderDistribution(0,0,0);
    renderTermStatus([],[],[],[]);
    renderScatterTerms([]);
    renderTermProgress([],[]);
    renderCourseRisk([]);
    renderTermsTable([]);
  }

  function loadScopeData(){
    var categoryid = getScopeCategoryId();

    if (!categoryid) {
      currentProgramData = null;
      hint('Selecciona una categoría (cualquier nivel).');
      setStatus('Sin categoría seleccionada.');
      resetVisuals();
      return;
    }

    var scopeName = getScopeCategoryName();
    hint('Cargando métricas del alcance: ' + scopeName + ' ...');
    setStatus('Cargando datos...');

    $.ajax({
      method: 'GET',
      url: ajaxUrl,
      dataType: 'json',
      data: {
        action: 'programdata',
        sesskey: sesskey,
        categoryid: categoryid,
        datefrom: getDateFrom(),
        dateto: getDateTo()
      }
    }).done(function(resp){
      if (!resp || !resp.success || !resp.data) {
        hint('No se pudieron obtener datos del alcance seleccionado.');
        setStatus('Error al cargar datos.');
        resetVisuals();
        return;
      }

      var d = resp.data;
      currentProgramData = d;

      var totals = d.totals || {};
      renderKPIs(totals);

      var ch = d.charts || {};
      var dist = ch.distribution || {active:0,inactive:0,never:0};

      renderDistribution(dist.active, dist.inactive, dist.never);
      renderPulse(totals.retention, totals.participation, totals.avgprogress);

      if (ch.term_status) {
        renderTermStatus(ch.term_status.labels || [], ch.term_status.active || [], ch.term_status.inactive || [], ch.term_status.never || []);
      } else {
        renderTermStatus([],[],[],[]);
      }

      if (ch.scatter_terms && ch.scatter_terms.points) {
        renderScatterTerms(ch.scatter_terms.points);
      } else {
        renderScatterTerms([]);
      }

      if (ch.term_progress) {
        renderTermProgress(ch.term_progress.labels || [], ch.term_progress.values || []);
      } else {
        renderTermProgress([],[]);
      }

      if (ch.course_risk && ch.course_risk.items) {
        renderCourseRisk(ch.course_risk.items);
      } else {
        renderCourseRisk([]);
      }

      renderTermsTable(d.table || []);

      hint('Alcance seleccionado: ' + scopeName);
      setStatus('Datos cargados para "' + scopeName + '" (incluye cursos directos y descendientes).');

    }).fail(function(){
      hint('Error al consultar datos del alcance.');
      setStatus('Error de comunicación AJAX.');
      resetVisuals();
    });
  }

  // -----------------------
  // Events
  // -----------------------
  $(document).ready(function(){

    var $cat1 = $('#mai-filter-cat1');
    var $cat2 = $('#mai-filter-cat2');
    var $prog = $('#mai-filter-program');

    loadTopCategories();
    resetVisuals();

    $cat1.on('change', function(){
      var v = $(this).val() || '0';
      resetSelect($cat2, 'Selecciona un nivel...');
      resetSelect($prog, 'Selecciona un programa académico...');
      loadSubcategories(v, $cat2, 'Selecciona un nivel...');
      loadScopeData();
    });

    $cat2.on('change', function(){
      var v = $(this).val() || '0';
      resetSelect($prog, 'Selecciona un programa académico...');
      loadSubcategories(v, $prog, 'Selecciona un programa académico...');
      loadScopeData();
    });

    $prog.on('change', function(){
      loadScopeData();
    });

    $('#mai-filter-from, #mai-filter-to').on('change', function(){
      loadScopeData();
    });

    $('#mai-btn-refresh').on('click', function(){
      loadScopeData();
    });

    $('#mai-btn-clear').on('click', function(){
      $('#mai-filter-from').val('');
      $('#mai-filter-to').val('');
      loadScopeData();
    });

    $(document).on('click', '[data-detail]', function(){
      openDetail($(this).data('detail'));
    });

    $('#mai-modal-close, #mai-modal-backdrop').on('click', function(){
      modalClose();
    });

    $('#mai-modal-back').on('click', function(e){
      e.preventDefault();
      popView();
    });

    $(document).on('click', '.mai-term-courses-btn', function(){
      var termid = $(this).data('termid');
      var termname = $(this).data('termname') || 'Subcategoría';

      pushView('Cursos de ' + termname,'Detalle de cursos con enfoque en avance y finalización total.',function(){
        renderCoursesForTerm(termid, termname);
      });
    });

    $(document).on('click', '#mai-modal-back-to-terms', function(){
      popView();
    });

    $(document).on('click', '.mai-course-activities-btn', function(){
      var courseid = $(this).data('courseid');
      var coursename = $(this).data('coursename') || 'Curso';

      pushView('Actividades de ' + coursename,'Desglose por actividad (completion habilitado).',function(){
        renderActivitiesForCourse(courseid, coursename);
      });
    });

    $(document).on('click', '#mai-modal-back-to-courses', function(){
      popView();
    });

  });

})(window.jQuery || window.$);
