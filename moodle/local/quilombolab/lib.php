<?php
defined('MOODLE_INTERNAL') || die();

/** "Projeto" no menu da trilha. */
function local_quilombolab_extend_navigation_course(navigation_node $node, stdClass $course, context_course $context) {
    if (!\local_quilombolab\project::is_available()) {
        return;
    }
    $node->add(get_string('project', 'local_quilombolab'), new moodle_url('/local/quilombolab/project.php', ['id' => $course->id]),
        navigation_node::TYPE_SETTING, null, 'local_quilombolab_project', new pix_icon('i/report', ''));
}

/** Na página inicial, que é a trilha do coletivo. */
function local_quilombolab_extend_navigation_frontpage(navigation_node $node, stdClass $course, context_course $context) {
    local_quilombolab_extend_navigation_course($node, $course, $context);
}
