<?php
namespace local_quilombolab\privacy;

use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\userlist;

/**
 * O complemento não guarda dados pessoais: os avisos que entrega ficam com o sistema de mensagens do Moodle. Ao abrir a página do projeto, informa ao WordPress o número da pessoa.
 */
class provider implements
        \core_privacy\local\metadata\provider,
        \core_privacy\local\request\plugin\provider,
        \core_privacy\local\request\core_userlist_provider {

    public static function get_metadata(collection $collection): collection {
        $collection->add_subsystem_link('core_message', [], 'privacy:metadata:core_message');
        return $collection->add_external_location_link('wordpress', ['userid' => 'privacy:metadata:wordpress:userid'], 'privacy:metadata:wordpress');
    }

    public static function get_contexts_for_userid(int $userid): contextlist {
        return new contextlist();
    }

    public static function get_users_in_context(userlist $userlist) {
    }

    public static function export_user_data(approved_contextlist $contextlist) {
    }

    public static function delete_data_for_all_users_in_context(\context $context) {
    }

    public static function delete_data_for_user(approved_contextlist $contextlist) {
    }

    public static function delete_data_for_users(approved_userlist $userlist) {
    }
}
