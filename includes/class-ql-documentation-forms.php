<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Formulários padronizados da documentação: o que cada um pergunta, por tipo de trilha.
 *
 * Baseados no Modelo Organizativo: uma formulação traz análise, caracterização, ações possíveis, dificuldades e resultados
 * esperados; um projeto traz abrangência, objetivos, planejamento, metodologia, gestão e avaliação.
 *
 * Cada campo: label, type (text, textarea, select ou checklist), help, required e options.
 * A chave de um campo não pode mudar depois de usada: é por ela que as respostas ficam guardadas.
 */
class QL_Documentation_Forms {
    
    const REQUEST = 'pedido';
    const SUBMISSION = 'submissao';
    
    const TEXT_LENGTH = 200;
    const TEXTAREA_LENGTH = 6000;
    
    public static function get_labels() {
        return [
            self::REQUEST => __('Pedido de criação de trilha', 'quilombo-lab'),
            self::SUBMISSION => __('Submissão de trilha', 'quilombo-lab')
        ];
    }
    
    /** Tipo de trilha => nome e para que serve */
    public static function get_types() {
        return [
            'aprendizagem' => [__('Aprendizagem', 'quilombo-lab'), __('Para adquirir conhecimentos e desenvolver habilidades.', 'quilombo-lab')],
            'criacao' => [__('Criação', 'quilombo-lab'), __('Para criar, construir e organizar projetos.', 'quilombo-lab')],
            'pesquisa' => [__('Pesquisa', 'quilombo-lab'), __('Para investigar problemas e buscar soluções.', 'quilombo-lab')]
        ];
    }
    
    /** @return array título da parte => [chave => campo] */
    public static function get_sections($form, $type) {
        $sections = $form === self::REQUEST ? self::get_request($type) : self::get_submission($type);
        return apply_filters('ql_documentation_sections', $sections, $form, $type);
    }
    
    /** @return array chave => campo, sem as partes */
    public static function get_fields($form, $type) {
        return array_merge(...array_values(self::get_sections($form, $type)));
    }
    
    private static function text($label, $help = '', $required = true) {
        return ['type' => 'text', 'label' => $label, 'help' => $help, 'required' => $required];
    }
    
    private static function area($label, $help = '', $required = true) {
        return ['type' => 'textarea', 'label' => $label, 'help' => $help, 'required' => $required];
    }
    
    private static function get_request($type) {
        $specific = [
            'aprendizagem' => [
                'publico' => self::area(__('Para quem é e o que a pessoa já precisa saber', 'quilombo-lab'), __('Se não precisa de conhecimento prévio, diga isso.', 'quilombo-lab')),
                'conteudos' => self::area(__('Conhecimentos e habilidades que a trilha desenvolve', 'quilombo-lab')),
                'metodologia' => self::area(__('Como se aprende na trilha', 'quilombo-lab'), __('Atividades previstas, na ordem, e o que cada pessoa ou grupo faz nelas.', 'quilombo-lab')),
                'avaliacao' => self::area(__('Como a aprendizagem é avaliada', 'quilombo-lab'), __('Autoavaliação, avaliação automática, por guias ou orientação, ou coletiva. Diga também o que é preciso para receber o certificado.', 'quilombo-lab'))
            ],
            'pesquisa' => [
                'pergunta' => self::area(__('Pergunta de pesquisa', 'quilombo-lab')),
                'conhecimento' => self::area(__('O que já se sabe', 'quilombo-lab'), __('Principais referências, incluindo os saberes do território e das comunidades.', 'quilombo-lab')),
                'metodologia' => self::area(__('Como a pesquisa será feita', 'quilombo-lab'), __('Coleta de dados, análise e validação.', 'quilombo-lab')),
                'etica' => self::area(__('Cuidados éticos', 'quilombo-lab'), __('Pessoas e comunidades envolvidas, consentimento, proteção dos dados e riscos. Se a pesquisa não envolve pessoas, diga isso.', 'quilombo-lab')),
                'retorno' => self::area(__('Como os resultados serão devolvidos e publicados', 'quilombo-lab')),
                'avaliacao' => self::area(__('Como o andamento e os resultados serão avaliados', 'quilombo-lab'))
            ],
            'criacao' => [
                'produto' => self::area(__('O que será criado e para quem', 'quilombo-lab')),
                'metodologia' => self::area(__('Como será feito', 'quilombo-lab'), __('Etapas: ideação, planejamento, desenvolvimento e testes.', 'quilombo-lab')),
                'uso' => self::area(__('Autoria, licença e uso do que for criado', 'quilombo-lab'), __('De quem é a autoria e quem pode usar, copiar e mudar.', 'quilombo-lab')),
                'continuidade' => self::area(__('Quem cuida depois de pronto', 'quilombo-lab'), __('Manutenção, guarda ou distribuição.', 'quilombo-lab')),
                'avaliacao' => self::area(__('Como o resultado será avaliado', 'quilombo-lab'))
            ]
        ];
        return [
            __('A trilha', 'quilombo-lab') => [
                'titulo' => self::text(__('Nome da trilha', 'quilombo-lab')),
                'apresentacao' => self::area(__('Apresentação', 'quilombo-lab'), __('Um ou dois parágrafos. Este texto vira a descrição da trilha na Escola e da página do projeto.', 'quilombo-lab')),
                'modalidade' => ['type' => 'select', 'label' => __('Modalidade', 'quilombo-lab'), 'help' => '', 'required' => true, 'options' => [
                    'individual' => __('Individual: cada pessoa percorre no seu tempo', 'quilombo-lab'),
                    'coletiva' => __('Coletiva: percorrida em círculos', 'quilombo-lab'),
                    'ambas' => __('Individual e coletiva', 'quilombo-lab')
                ]],
                'abrangencia' => self::text(__('Abrangência', 'quilombo-lab'), __('O território em que a trilha atua: um lugar, uma comunidade, uma região ou qualquer lugar.', 'quilombo-lab')),
                'duracao' => self::text(__('Duração prevista', 'quilombo-lab'), __('Por exemplo: 8 semanas, 4 horas por semana.', 'quilombo-lab'))
            ],
            __('O problema e os objetivos', 'quilombo-lab') => [
                'analise' => self::area(__('Problema ou oportunidade', 'quilombo-lab'), __('Qual é a situação hoje, quem ela afeta e por que esta trilha é necessária.', 'quilombo-lab')),
                'objetivos' => self::area(__('Objetivos', 'quilombo-lab'), __('Um por linha.', 'quilombo-lab')),
                'resultados' => self::area(__('Resultados esperados', 'quilombo-lab'), __('O que terá mudado quando a trilha terminar e como isso poderá ser percebido.', 'quilombo-lab'))
            ],
            sprintf(__('Sobre a trilha de %s', 'quilombo-lab'), mb_strtolower(self::get_types()[$type][0])) => $specific[$type],
            __('Condições', 'quilombo-lab') => [
                'recursos' => self::area(__('Recursos', 'quilombo-lab'), __('O que já existe e o que falta: materiais, espaço, equipamentos e dinheiro.', 'quilombo-lab')),
                'dificuldades' => self::area(__('Dificuldades prováveis', 'quilombo-lab'), __('Obstáculos previstos e o que fazer se acontecerem.', 'quilombo-lab'), false),
                'equipe' => self::area(__('Pessoas e papéis', 'quilombo-lab'), __('Quem já participa e que papéis faltam: orientação, operação, comunicação, documentação e gestão. Quem faz o pedido será guia.', 'quilombo-lab'), false)
            ]
        ];
    }
    
    private static function get_submission($type) {
        $specific = [
            'aprendizagem' => [
                'conteudos' => self::area(__('Conhecimentos e habilidades que a trilha desenvolve', 'quilombo-lab')),
                'avaliacao' => self::area(__('Como a aprendizagem é avaliada', 'quilombo-lab'), __('Critérios, quem avalia e o que é preciso para receber o certificado.', 'quilombo-lab')),
                'teste' => self::area(__('Quem já percorreu a trilha e o que mudou depois disso', 'quilombo-lab'), '', false)
            ],
            'pesquisa' => [
                'metodologia' => self::area(__('Método', 'quilombo-lab'), __('Como os dados são coletados, analisados e validados, com o necessário para outra pessoa repetir.', 'quilombo-lab')),
                'resultados' => self::area(__('Resultados até agora', 'quilombo-lab'), __('Se a pesquisa ainda vai começar, diga em que etapa está.', 'quilombo-lab')),
                'etica' => self::area(__('Cuidados éticos tomados', 'quilombo-lab'), __('Consentimento, proteção dos dados e consulta às comunidades envolvidas.', 'quilombo-lab'))
            ],
            'criacao' => [
                'produto' => self::area(__('O que foi ou está sendo criado', 'quilombo-lab'), __('Em que etapa está e onde pode ser visto.', 'quilombo-lab')),
                'metodologia' => self::area(__('Como refazer', 'quilombo-lab'), __('Materiais, passos e decisões importantes, para outra pessoa poder reproduzir ou adaptar.', 'quilombo-lab')),
                'continuidade' => self::area(__('Quem cuida depois de pronto', 'quilombo-lab'))
            ]
        ];
        $checks = [
            'aprendizagem' => [
                'avaliacao' => __('Cada atividade avaliada tem critérios escritos', 'quilombo-lab'),
                'percorrida' => __('Outra pessoa percorreu a trilha do começo ao fim', 'quilombo-lab')
            ],
            'pesquisa' => [
                'plano' => __('O plano de pesquisa e os instrumentos de coleta estão na pasta de documentos', 'quilombo-lab'),
                'consentimento' => __('Há consentimento registrado das pessoas pesquisadas, ou a pesquisa não envolve pessoas', 'quilombo-lab'),
                'referencias' => __('As referências estão na trilha', 'quilombo-lab')
            ],
            'criacao' => [
                'registro' => __('As etapas e decisões do processo estão registradas na pasta de documentos', 'quilombo-lab'),
                'produto' => __('O que foi criado, ou a versão atual, está na trilha ou tem o endereço nela', 'quilombo-lab')
            ]
        ];
        return [
            __('A trilha', 'quilombo-lab') => [
                'entrega' => self::area(__('O que a trilha oferece', 'quilombo-lab'), __('Um resumo de como ela ficou.', 'quilombo-lab')),
                'mudancas' => self::area(__('O que mudou desde o pedido de criação', 'quilombo-lab'), __('Objetivos, atividades, prazos ou pessoas. Deixe vazio se nada mudou ou se não houve pedido.', 'quilombo-lab'), false)
            ],
            sprintf(__('Sobre a trilha de %s', 'quilombo-lab'), mb_strtolower(self::get_types()[$type][0])) => $specific[$type],
            __('Autoria', 'quilombo-lab') => [
                'autoria' => self::area(__('Autoria e fontes', 'quilombo-lab'), __('Quem fez a trilha e de onde vêm os textos, imagens e outros materiais de outras pessoas.', 'quilombo-lab')),
                'licenca' => ['type' => 'select', 'label' => __('Licença do material próprio', 'quilombo-lab'), 'help' => '', 'required' => true, 'options' => [
                    'by-sa' => __('CC BY-SA: usar e mudar, com crédito e a mesma licença', 'quilombo-lab'),
                    'by' => __('CC BY: usar e mudar, com crédito', 'quilombo-lab'),
                    'by-nc-sa' => __('CC BY-NC-SA: como a CC BY-SA, sem uso comercial', 'quilombo-lab'),
                    'cc0' => __('CC0: domínio público', 'quilombo-lab'),
                    'outra' => __('Outra, explicada em Autoria e fontes', 'quilombo-lab')
                ]]
            ],
            __('Conferência', 'quilombo-lab') => [
                'conferencia' => ['type' => 'checklist', 'label' => __('O que já está pronto', 'quilombo-lab'), 'required' => false,
                    'help' => __('Marque o que você conferiu. Se faltar algo, explique abaixo.', 'quilombo-lab'),
                    'options' => [
                        'descricao' => __('A descrição e os objetivos estão na página da trilha', 'quilombo-lab'),
                        'atividades' => __('As atividades estão na ordem e com a conclusão configurada', 'quilombo-lab'),
                        'documentos' => __('Os documentos do projeto estão na pasta de documentos', 'quilombo-lab')
                    ] + $checks[$type] + [
                        'acessibilidade' => __('As imagens têm descrição e os vídeos têm legenda ou transcrição', 'quilombo-lab'),
                        'privacidade' => __('Não há dados pessoais de ninguém publicados sem autorização', 'quilombo-lab')
                    ]],
                'faltando' => self::area(__('O que falta e por quê', 'quilombo-lab'), __('Obrigatório se algum item ficou sem marcar.', 'quilombo-lab'), false)
            ]
        ];
    }
    
    // ------------------------------------------------------------------- Respostas
    
    /** Só o que o formulário pergunta, limpo */
    public static function read($form, $type, $data) {
        $answers = [];
        foreach (self::get_fields($form, $type) as $key => $field) {
            $value = $data[$key] ?? null;
            if ($field['type'] === 'checklist') {
                $answers[$key] = array_values(array_intersect(array_keys($field['options']), array_filter((array) $value, 'is_string')));
                continue;
            }
            $value = is_string($value) ? $value : '';
            if ($field['type'] === 'select') {
                $answers[$key] = isset($field['options'][$value]) ? $value : '';
            } elseif ($field['type'] === 'text') {
                $answers[$key] = mb_substr(sanitize_text_field($value), 0, self::TEXT_LENGTH);
            } else {
                $answers[$key] = mb_substr(trim(sanitize_textarea_field($value)), 0, self::TEXTAREA_LENGTH);
            }
        }
        return $answers;
    }
    
    /** @return string[] nomes dos campos que faltam para enviar */
    public static function get_missing($form, $type, $answers) {
        $missing = [];
        $fields = self::get_fields($form, $type);
        foreach ($fields as $key => $field) {
            if (!empty($field['required']) && ($answers[$key] ?? '') === '') {
                $missing[] = $field['label'];
            }
        }
        if (isset($fields['conferencia'], $fields['faltando']) && ($answers['faltando'] ?? '') === ''
            && count($answers['conferencia'] ?? []) < count($fields['conferencia']['options'])) {
            $missing[] = $fields['faltando']['label'];
        }
        return $missing;
    }
}
