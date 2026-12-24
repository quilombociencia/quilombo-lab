<?php
defined('MOODLE_INTERNAL') || die();

/**
 * "Minhas tarefas" no Painel: as tarefas abertas da pessoa em todos os projetos, só para consulta.
 *
 * As tarefas são pedidas depois que a página aparece, para o Painel não esperar pelo WordPress.
 */
class block_quilombolab extends block_base {

    public function init() {
        $this->title = get_string('pluginname', 'block_quilombolab');
    }

    public function applicable_formats() {
        return ['my' => true];
    }

    public function get_content() {
        if ($this->content !== null) {
            return $this->content;
        }
        $this->content = (object) ['text' => '', 'footer' => ''];
        if (!isloggedin() || isguestuser() || !class_exists('\local_quilombolab\project') || !\local_quilombolab\project::is_available()) {
            return $this->content;
        }

        $id = 'block-quilombolab-' . $this->instance->id;
        $this->content->text = html_writer::div(get_string('loading', 'block_quilombolab'), '', ['id' => $id, 'aria-live' => 'polite']);
        $error = json_encode(get_string('tasks_error', 'local_quilombolab'), JSON_HEX_TAG);
        $this->page->requires->js_amd_inline("
            require(['core/ajax'], function(Ajax) {
                var box = document.getElementById('$id');
                Ajax.call([{methodname: 'local_quilombolab_get_my_tasks', args: {}}])[0].then(function(result) {
                    box.innerHTML = result.html;
                    return result;
                }).catch(function() {
                    box.textContent = $error;
                });
            });
        ");
        return $this->content;
    }
}
