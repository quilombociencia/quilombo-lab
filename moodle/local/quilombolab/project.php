<?php
// Página do projeto da trilha: só consulta, com os dados pedidos ao WordPress na hora.
require('../../config.php');

$id = required_param('id', PARAM_INT);
$course = get_course($id);
require_login($course);

$PAGE->set_url('/local/quilombolab/project.php', ['id' => $course->id]);
$PAGE->set_context(context_course::instance($course->id));
$PAGE->set_pagelayout('incourse');
$PAGE->set_title(get_string('project', 'local_quilombolab') . ': ' . format_string($course->fullname));
$PAGE->set_heading(format_string($course->fullname));
$PAGE->set_secondary_active_tab('local_quilombolab_project');

// A espera pelo WordPress não pode segurar as outras páginas da mesma pessoa.
\core\session\manager::write_close();
$data = \local_quilombolab\project::get((int) $course->id, isguestuser() ? 0 : (int) $USER->id);

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('project', 'local_quilombolab'));
if ($data['status'] === 'ok') {
    echo $OUTPUT->render_from_template('local_quilombolab/project', $data);
} else {
    echo $OUTPUT->notification(get_string('project_' . $data['status'], 'local_quilombolab'),
        $data['status'] === 'error' ? 'warning' : 'info', false);
}
echo $OUTPUT->footer();
