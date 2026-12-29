<?php
defined('MOODLE_INTERNAL') || die();

// Trilhas criadas, alteradas ou excluídas, atividades e suas conclusões e mudanças em inscrições, papéis, grupos e agrupamentos:
// o WordPress é avisado na hora.
$observers = array_map(fn($event) => [
    'eventname' => '\core\event\\' . $event,
    'callback' => '\local_quilombolab\notifier::observe',
    'internal' => false, // Só depois de a mudança estar gravada.
], [
    'course_created', 'course_updated', 'course_restored', 'course_deleted',
    'course_module_created', 'course_module_updated', 'course_module_deleted', 'course_module_completion_updated',
    'user_enrolment_created', 'user_enrolment_updated', 'user_enrolment_deleted',
    'role_assigned', 'role_unassigned',
    'group_created', 'group_updated', 'group_deleted', 'group_member_added', 'group_member_removed',
    'grouping_created', 'grouping_updated', 'grouping_deleted', 'grouping_group_assigned', 'grouping_group_unassigned',
]);

// Arquivos acrescentados ou retirados de uma pasta: pode ser a dos documentos do projeto.
$observers[] = [
    'eventname' => '\mod_folder\event\folder_updated',
    'callback' => '\local_quilombolab\notifier::observe',
    'internal' => false,
];
