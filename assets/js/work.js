/**
 * Ações, subtarefas e horas das tarefas (QL_Work): cada pedido devolve a parte da tela atualizada
 */
(function($) {
    'use strict';
    
    function send($panel, data) {
        if ($panel.data('busy')) {
            return;
        }
        $panel.data('busy', true).attr('aria-busy', 'true');
        
        var body = [{name: 'action', value: 'ql_work'}, {name: 'nonce', value: ql_work.nonce}, {name: 'task_id', value: $panel.data('task-id') || ''}].concat(data);
        $.post(ql_work.ajax_url, body, null, 'json').done(function(response) {
            if (!response.success) {
                fail($panel, response.data);
                return;
            }
            // Nas listas só há os botões: a página toda mudou
            if ($panel.is('[data-work-reload]')) {
                location.reload();
                return;
            }
            if (data.some(function(field) { return field.name === 'op' && field.value !== 'view'; })) {
                window.qlWorkChanged = true;
            }
            // A mesma tarefa pode estar na página e no formulário aberto sobre ela
            $panel.add($('.ql-work:not([data-work-reload])').filter(function() {
                return $(this).data('task-id') == $panel.data('task-id');
            })).replaceWith(response.data.html);
        }).fail(function() {
            fail($panel, 'Não foi possível falar com o servidor. Tente novamente.');
        });
    }
    
    function fail($panel, message) {
        $panel.data('busy', false).removeAttr('aria-busy');
        var $message = $panel.find('.ql-work-message');
        if ($message.length) {
            $message.text(message).prop('hidden', false);
            $message[0].scrollIntoView({block: 'nearest'});
        } else {
            alert(message);
        }
        $panel.find('input[type=checkbox][data-work]').each(function() {
            this.checked = this.defaultChecked;
        });
    }
    
    $(document).on('submit', '.ql-work form[data-work]', function(e) {
        e.preventDefault();
        send($(this).closest('.ql-work'), $(this).serializeArray().concat({name: 'op', value: $(this).data('work')}));
    });
    
    $(document).on('click', '.ql-work button[data-work]', function() {
        var $button = $(this);
        if ($button.data('confirm') && !confirm($button.data('confirm'))) {
            return;
        }
        send($button.closest('.ql-work'), [
            {name: 'op', value: $button.data('work')},
            {name: 'entry_id', value: $button.data('entry-id') || ''},
            {name: 'action_id', value: $button.data('action-id') || ''}
        ]);
    });
    
    $(document).on('change', '.ql-work input[type=checkbox][data-work]', function() {
        var on = this.checked ? 1 : '';
        send($(this).closest('.ql-work'), [
            {name: 'op', value: $(this).data('work')},
            {name: 'action_id', value: $(this).data('action-id') || ''},
            {name: 'done', value: on},
            {name: 'on', value: on}
        ]);
    });
    
    // Cada tarefa tem o seu tipo de trabalho
    $(document).on('change', '.ql-work select[name=task_id]', function() {
        var type = $(this).find('option:selected').data('work-type');
        if (type) {
            $(this).closest('form').find('[name=work_type]').val(type);
        }
    });
    
    // Conta pelo relógio, porque o navegador atrasa os intervalos em abas escondidas
    setInterval(function() {
        $('.ql-work-clock.is-running').each(function() {
            if (!this.startedAt) {
                this.startedAt = Date.now() - $(this).data('seconds') * 1000;
            }
            var seconds = Math.floor((Date.now() - this.startedAt) / 1000);
            var two = function(value) { return (value < 10 ? '0' : '') + value; };
            this.textContent = Math.floor(seconds / 3600) + ':' + two(Math.floor(seconds / 60) % 60) + ':' + two(seconds % 60);
        });
    }, 1000);
    
    // Usado pelo formulário da tarefa
    window.qlLoadWork = function(taskId, $place) {
        var $panel = $('<div class="ql-work">').data('task-id', taskId).appendTo($place.empty());
        send($panel, [{name: 'op', value: 'view'}]);
    };
})(jQuery);
