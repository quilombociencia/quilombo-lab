<?php
namespace local_quilombolab;

use core_course\hook\after_form_definition;
use core_course\hook\after_form_definition_after_data;
use core_course\hook\after_form_validation;

/**
 * Campo "Tipo da trilha" no formulário do Moodle.
 *
 * O tipo não é guardado: ele é a categoria. Escolher um tipo leva a trilha para a categoria dele ao salvar, e o
 * WordPress continua lendo só a categoria.
 */
class course_type {

    private const FIELD = 'quilombolab_type';
    private const GROUP = 'quilombolab_typegroup';
    /** Tipo e categoria mostrados à pessoa, para saber qual dos dois campos ela mudou. */
    private const SHOWN = 'quilombolab_shown';

    /** O que o nome de uma categoria precisa conter, sem acentos. Os mesmos termos que o WordPress reconhece. */
    private const TERMS = [
        'pesquisa' => ['pesquisa', 'research'],
        'criacao' => ['criacao', 'creation', 'arte', 'design'],
        'aprendizagem' => ['aprendizagem', 'learning'],
    ];

    /** Tipo definido por uma categoria ou pelas que a contêm; vazio se nenhuma define. Mesma ordem do WordPress. */
    public static function of_category(int $categoryid): string {
        global $DB;

        $path = $categoryid ? $DB->get_field('course_categories', 'path', ['id' => $categoryid]) : '';
        $ids = array_filter(explode('/', (string) $path));
        if (!$ids) {
            return '';
        }
        $names = $DB->get_records_list('course_categories', 'id', $ids, 'depth', 'id, name');
        $names = array_map(fn($category) => \core_text::strtolower(\core_text::specialtoascii($category->name)), $names);

        // A Assembleia vale em qualquer nível, mesmo dentro de outra.
        foreach ($names as $name) {
            if (strpos($name, 'assembleia') !== false) {
                return 'assembleia';
            }
        }
        foreach ($names as $name) {
            foreach (self::TERMS as $type => $terms) {
                foreach ($terms as $term) {
                    if (strpos($name, $term) !== false) {
                        return $type;
                    }
                }
            }
        }
        return '';
    }

    /** Categoria de cada tipo: a criada ou reconhecida na instalação ou, se ela não serve mais, a primeira do tipo. */
    private static function get_categories(): array {
        global $DB;

        $known = json_decode((string) get_config('local_quilombolab', 'categories'), true) ?: [];
        $found = [];
        foreach (array_keys(setup::CATEGORIES) as $type) {
            if (!empty($known[$type]) && self::of_category((int) $known[$type]) === $type) {
                $found[$type] = (int) $known[$type];
            }
        }
        if (count($found) < count(setup::CATEGORIES)) {
            foreach ($DB->get_fieldset_sql('SELECT id FROM {course_categories} ORDER BY depth, sortorder') as $id) {
                $type = self::of_category((int) $id);
                if ($type !== '') {
                    $found += [$type => (int) $id];
                }
            }
        }
        return $found;
    }

    /** Tipos que a pessoa pode escolher nesta trilha => categoria de destino. */
    private static function get_choices(\stdClass $course, int $categoryid): array {
        $capability = empty($course->id) ? 'moodle/course:create' : 'moodle/course:changecategory';
        if (!empty($course->id) && !has_capability($capability, \context_course::instance($course->id))) {
            return [];
        }
        $current = self::of_category($categoryid);
        $choices = [];
        foreach (self::get_categories() as $type => $id) {
            if ($type === $current) {
                $choices[$type] = $categoryid;
            } else if (has_capability($capability, \context_coursecat::instance($id))) {
                $choices[$type] = $id;
            }
        }
        return array_replace(array_intersect_key(setup::CATEGORIES, $choices), $choices);
    }

    /** Categoria atual da trilha ou, em uma trilha nova, a do endereço da página. */
    private static function get_category_id(\course_edit_form $form): int {
        $course = $form->get_course();
        $context = $form->get_context();
        return !empty($course->id) ? (int) $course->category
            : ($context->contextlevel === CONTEXT_COURSECAT ? (int) $context->instanceid : 0);
    }

    public static function add_field(after_form_definition $hook): void {
        $mform = $hook->mform;
        $course = $hook->formwrapper->get_course();
        $categoryid = self::get_category_id($hook->formwrapper);
        $choices = self::get_choices($course, $categoryid);
        if (!$choices || !$mform->elementExists('category')) {
            return;
        }

        $radios = [];
        foreach (array_keys($choices) as $type) {
            $label = \html_writer::tag('strong', get_string('type_' . $type, 'local_quilombolab')) . ': '
                . get_string('type_' . $type . '_desc', 'local_quilombolab');
            $radios[] = $mform->createElement('radio', self::FIELD, '', $label, $type);
        }
        $group = $mform->createElement('group', self::GROUP, get_string('coursetype', 'local_quilombolab'), $radios, '<div class="w-100"></div>', false);
        $mform->insertElementBefore($group, 'category');
        $mform->addHelpButton(self::GROUP, 'coursetype', 'local_quilombolab');
        $mform->setType(self::FIELD, PARAM_ALPHA);

        $current = self::of_category($categoryid);
        // A categoria padrão do Moodle não é uma escolha: em uma trilha nova, o tipo só vem marcado se ela foi pedida
        // no endereço. Ao salvar, vale só o que a pessoa marcou.
        if ($current !== '' && (!empty($course->id) || (!data_submitted() && optional_param('category', 0, PARAM_INT)))) {
            $mform->setDefault(self::FIELD, $current);
        }
        $mform->addElement('hidden', self::SHOWN, '');
        $mform->setType(self::SHOWN, PARAM_RAW);
    }

    /**
     * Acertar tipo e categoria entre si. Vale o que a pessoa mudou; se mudou os dois e não combinam, vale o tipo.
     * Uma subcategoria do tipo escolhido é mantida.
     */
    public static function apply(after_form_definition_after_data $hook): void {
        $mform = $hook->mform;
        if (!$mform->elementExists(self::GROUP)) {
            return;
        }

        $type = (string) $mform->getSubmitValue(self::FIELD);
        $category = $mform->getSubmitValue('category');
        if (!$mform->isSubmitted() || $category === null) {
            $type = (string) ($mform->_defaultValues[self::FIELD] ?? '');
            $category = self::get_category_id($hook->formwrapper);
            $mform->setConstant(self::SHOWN, $type . ':' . $category);
            return;
        }

        $category = (int) (is_array($category) ? reset($category) : $category);
        $of_category = self::of_category($category);
        [$showntype, $showncategory] = explode(':', $mform->getSubmitValue(self::SHOWN) . ':');
        $choices = self::get_choices($hook->formwrapper->get_course(), self::get_category_id($hook->formwrapper));
        if ($type !== $of_category && ($type !== '' || $of_category !== '')) {
            if ($type !== '' && isset($choices[$type]) && ($type !== $showntype || $category === (int) $showncategory)) {
                $category = $choices[$type];
                $mform->setConstant('category', $category);
            } else if ($category !== (int) $showncategory && $of_category !== '') {
                $type = $of_category;
                $mform->setConstants([self::FIELD => $type]); // setConstant não alcança campos dentro de um grupo.
            }
        }
        $mform->setConstant(self::SHOWN, $type . ':' . $category);
    }

    /** Uma trilha nova precisa de um tipo. As que já existem podem continuar sem ele. */
    public static function validate(after_form_validation $hook): void {
        $data = $hook->get_data();
        if (!array_key_exists(self::SHOWN, $data)) {
            return;
        }
        $type = (string) ($data[self::FIELD] ?? '');
        $choices = self::get_choices($hook->formwrapper->get_course(), self::get_category_id($hook->formwrapper));
        if ($type === '' ? empty($data['id']) : !isset($choices[$type]) && self::of_category((int) $data['category']) !== $type) {
            $hook->add_errors([self::GROUP => get_string('coursetype_required', 'local_quilombolab')]);
        }
    }
}
