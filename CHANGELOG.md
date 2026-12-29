# Changelog - Quilombo Laboratório de Projetos

Todas as mudanças notáveis neste projeto serão documentadas neste arquivo.

O formato é baseado em [Keep a Changelog](https://keepachangelog.com/pt-BR/1.0.0/),
e este projeto adere ao [Semantic Versioning](https://semver.org/lang/pt-BR/spec/v2.0.0.html).

## [1.18.1] - 2026-12-28

### Corrigido
- Os papéis Orientação, Operação, Comunicação, Documentação e Gestão não apareciam nos perfis do Moodle nem, para quem não administra, nas listas de participantes. O complemento os acrescenta aos papéis visíveis em perfis, uma única vez: se a administração do Moodle esconder algum depois, ele continua escondido
- O perfil completo do Moodle passa a mostrar os papéis da pessoa no coletivo e em cada trilha. O complemento do Moodle passa para a versão 1.10.1

## [1.18.0] - 2026-12-28

### Adicionado
- Laboratório > Documentação: formulários padronizados para pedir a criação de uma trilha e para submeter a trilha pronta, com perguntas próprias para aprendizagem, criação e pesquisa. Têm rascunho, envio, avaliação (aprovar, devolver para ajustes ou vetar) e histórico
- Pedido aprovado: a trilha é criada no Moodle, oculta, na categoria do tipo e com quem pediu como guia. O projeto nasce sem página pública
- Submissão aprovada: a trilha fica visível no Moodle e o projeto é publicado
- Cada formulário a avaliar vira tarefa no quadro do coletivo, e cada trilha a montar, no quadro do projeto. As pessoas são avisadas de cada etapa
- Se o Moodle não responder ou o envio estiver desligado, a etapa fica pendente e é retomada na sincronização
- A descrição da pasta de documentos aparece no projeto e pode ser mudada nele ou na trilha. Guias e o papel Documentação podem mudá-la. Se os dois lados mudarem, vale o Moodle
- Ligação para a Documentação na página "Projeto" de cada trilha no Moodle. O complemento do Moodle passa para a versão 1.10.0

### Alterado
- A descrição padrão da pasta passa a ser "Repositório de documentos do projeto.", também nas pastas que tinham a descrição anterior. As que foram personalizadas não mudam

## [1.17.0] - 2026-12-28

### Adicionado
- Repositório de documentos: cada trilha do Moodle recebe a atividade Pasta "Documentação do projeto". É criada nas trilhas que já existem e nas novas, com o envio ao Moodle ligado, e criada de novo se for excluída
- Os documentos aparecem na página pública do projeto e, no painel, na página de quadros do projeto, organizados pelas subpastas. Mudanças na pasta chegam na hora
- O papel Documentação pode mudar os arquivos dessa pasta, e só dela
- O complemento do Moodle passa para a versão 1.9.0

### Segurança
- Só abre os documentos quem pode ver o projeto. O endereço do arquivo no Moodle é assinado e vale por 5 minutos, e o token da integração não é exposto
- Pasta oculta ou com restrição de acesso no Moodle não aparece no Laboratório

## [1.16.0] - 2026-12-28

### Adicionado
- Avisos do Laboratório entregues como notificações do Moodle, em três tipos: tarefas, finanças e participação. Cada pessoa escolhe no Moodle como receber cada tipo. Quem não tem conta ligada ao Moodle recebe por e-mail
- Tarefas: aviso ao receber uma tarefa e quando o prazo termina hoje ou amanhã. As atividades que vêm do Moodle ficam de fora, porque ele já avisa delas
- Finanças: comprovante que falta, lançamento a conferir e efetivar, e cada etapa das contestações de lançamentos
- Participação: consultas, contestações e assembleias, com lembrete na véspera e resultado
- Situação da entrega e aviso de teste na página do Moodle. O complemento do Moodle passa para a versão 1.8.0
- Página pública de cada consulta e contestação, com situação, votos e formulários. Só quem participa vê nomes e comentários dos votos

### Alterado
- Participação refeita no painel, com abas de consultas e contestações, formulários de criação e uma tela para cada item. Funciona sem JavaScript e sem o Ninja Forms
- A consulta fica aberta até o prazo e só encerra antes se todas as pessoas apoiarem. Sem quórum, encerra sem decisão. Um bloqueio impede a aprovação. Preocupações e bloqueios precisam de explicação
- Contestação sem resposta no prazo vai à votação. Resposta sem análise no prazo vale como aceita
- Consultas e contestações públicas não mostram os recursos do WP Involve, exceto o aviso de cookies

### Corrigido
- Os botões de criar consulta, votar e criar contestação não funcionavam
- Os votos na página pública nunca seriam contados
- A página mostrava um trecho de código e um aviso falso de que as contestações estavam desligadas
- Quem respondia pela ação contestada nunca era identificado, e nenhuma contestação chegava à votação
- Quem estava em duas instâncias consultadas contava duas vezes no quórum
- "Habilitar Notificações" e "Receber notificações do Laboratório" não tinham efeito

### Segurança
- Consultas e contestações de projetos fechados não são publicadas no blog e só aparecem para quem participa

## [1.15.20] - 2026-12-28

### Corrigido
- Contadores da página de instâncias: agora incluem as instâncias que fazem parte de outras e os círculos completos, que antes ficavam de fora
- "Coletivo" e "Círculos na trilha do coletivo" davam sempre zero. Agora usam o projeto marcado como coletivo
- Grafo da página de instâncias: o coletivo aparece quando há círculo completo ou ativo na trilha dele, com a cor da legenda e o nome inteiro dentro do desenho
- O Modo Descentralizado mostrado na página exige também o círculo na trilha do coletivo, como a lista de requisitos já dizia

## [1.15.19] - 2026-12-28

### Corrigido
- O grafo "Visualização Organizacional" supunha ligações. No modo Descentralizado, agora só mostra os vínculos registrados entre instâncias. No modo Assembleia, só liga as instâncias a uma assembleia ativa e não inventa uma quando não há
- Esse grafo não mostrava as instâncias que fazem parte de outras

## [1.15.18] - 2026-12-28

### Corrigido
- No modo Inativo, os grafos de governança mostravam ligações sem significado. Agora mostram vínculos reais: cada pessoa ligada às instâncias de que participa e, no grafo só de instâncias, as que têm pessoas em comum
- No modo Assembleia, um erro de JavaScript impedia o ajuste do zoom do grafo

## [1.15.17] - 2026-12-28

### Corrigido
- As ligações do grafo de governança não eram desenhadas. Agora aparecem, em cinza visível no fundo branco e com espessura conforme o peso

## [1.15.16] - 2026-12-28

### Alterado
- A biblioteca do grafo de governança (vis-network 9.1.6) vem de uma cópia no próprio plugin, em `assets/vendor/vis-network`, e não mais do unpkg

## [1.15.15] - 2026-12-28

### Alterado
- A biblioteca do calendário (FullCalendar 6.1.8) vem de uma cópia no próprio plugin, em `assets/vendor/fullcalendar`, e não mais do jsDelivr. Quem tinha outro endereço nas configurações avançadas continua com ele

## [1.15.14] - 2026-12-28

### Alterado
- A biblioteca dos mapas (Leaflet 1.9.4 e Leaflet.draw 1.0.4) vem de uma cópia no próprio plugin, em `assets/vendor`, e não mais do unpkg. As imagens dos mapas e a busca de endereços continuam no OpenStreetMap

## [1.15.13] - 2026-12-28

### Alterado
- Os ícones das páginas públicas (Font Awesome 6.0.0) vêm de uma cópia no próprio plugin, em `assets/vendor/fontawesome`, e não mais do cdnjs. Quem tinha outro endereço nas configurações avançadas continua com ele

## [1.15.12] - 2026-12-28

### Corrigido
- O aviso de cookies do WP Involve volta às páginas do Laboratório. Reações, compartilhamento, áudio e registro de visitas continuam fora

## [1.15.11] - 2026-12-28

### Alterado
- O WP Involve não atua mais nas páginas do Laboratório (projetos, quadros e páginas com conteúdo do plugin): saem reações, compartilhamento, áudio, aviso de cookies e registro de visitas. No resto do site, nada muda

## [1.15.10] - 2026-12-28

### Corrigido
- Endereço de quadro inexistente ou não público responde com código 404, e não mais 200. A mensagem na página continua

## [1.15.9] - 2026-12-28

### Segurança
- Os dados da tarefa, na API e no AJAX, não trazem mais os e-mails de quem criou, do responsável e de quem aparece no histórico

## [1.15.8] - 2026-12-28

### Segurança
- O detalhe da tarefa, na página pública do quadro, mostra os campos como texto, sem interpretar HTML

### Corrigido
- O detalhe da tarefa dava erro de permissão até para quem tem acesso
- Cartões do quadro público só são clicáveis para quem pode ver o detalhe. Para essas pessoas, também abrem pelo teclado

## [1.15.7] - 2026-12-28

### Corrigido
- Página pública do quadro e detalhe da tarefa mostravam toda prioridade como "Normal"
- Etiquetas de prioridade sem cor nas páginas públicas

## [1.15.6] - 2026-12-28

### Alterado
- Título da página do projeto alinhado à borda do conteúdo

## [1.15.5] - 2026-12-28

### Alterado
- Em telas estreitas, a rolagem lateral do quadro público para coluna a coluna

## [1.15.4] - 2026-12-28

### Alterado
- Título da página pública do quadro alinhado à borda do quadro

## [1.15.3] - 2026-12-28

### Alterado
- Colunas do quadro público podem ficar mais estreitas (mínimo de 215px), para cinco colunas caberem sem rolagem lateral em telas largas

## [1.15.2] - 2026-12-28

### Alterado
- Página pública do quadro mais larga, com a mesma largura da página do projeto

## [1.15.1] - 2026-12-28

### Alterado
- Quadro de tarefas das páginas públicas mais baixo: as colunas ficam lado a lado, cada uma com rolagem própria, e os cartões ficaram mais compactos. Em telas estreitas, o quadro rola para o lado

## [1.15.0] - 2026-12-24

### Adicionado
- Quando uma trilha é excluída no Moodle, o projeto dela é arquivado: sai das listas e páginas públicas, o quadro fica só para consulta e o fundo na Gestão Coletiva para de receber. Tarefas, horas, participantes e finanças ficam guardados. O Moodle avisa na hora, e a rotina de 15 minutos confere, para o caso de o aviso se perder
- O projeto só é arquivado se o Moodle confirmar que a trilha não existe mais e se a exclusão tiver sido avisada por ele ou estiver no registro dele. Sem isso, nada muda, e a página do Moodle mostra um aviso
- Projeto concluído ou cancelado fica como está. Projeto arquivado por esse motivo pode ser reativado e segue sem ligação com o Moodle
- Complemento do Moodle 1.7.0

### Corrigido
- Projeto de trilha excluída gerava erros de sincronização a cada 15 minutos

## [1.14.0] - 2026-12-24

### Adicionado
- Campo "Tipo da trilha" no formulário do Moodle, com uma explicação de cada tipo: Aprendizagem, Pesquisa, Criação ou Assembleia. É obrigatório em trilhas novas. Ao salvar, a trilha vai para a categoria do tipo escolhido, e o projeto nasce com o quadro certo. Requer Moodle 4.4 ou mais novo
- Complemento do Moodle 1.6.0

### Corrigido
- Trilha da categoria Aprendizagem com "arte", "design" ou "pesquisa" no nome virava Criação ou Pesquisa. Agora vale a categoria, e o nome só conta quando ela não diz o tipo. Projetos existentes não mudam até a trilha mudar de categoria
- A primeira categoria do Moodle era sempre tratada como Aprendizagem, mesmo com outro nome

## [1.13.0] - 2026-12-24

### Adicionado
- Bloco "Minhas tarefas" no Painel do Moodle, só para consulta: as tarefas abertas da pessoa em todos os projetos em andamento e as atividades que ela ainda não concluiu, por prazo, com as atrasadas em destaque. Cada uma leva à atividade ou ao quadro
- O instalador salva também o bloco, na pasta `blocks/` do Moodle. Se o servidor web não puder gravar nela, o resto funciona sem o bloco e a página do Moodle explica o que falta
- Complemento do Moodle 1.5.0

## [1.12.0] - 2026-12-24

### Adicionado
- Página "Projeto" dentro de cada trilha do Moodle, só para consulta: quadro com as tarefas e o que é da pessoa, círculos, núcleos e assembleias, e os totais da Gestão Coletiva. Os dados são pedidos ao WordPress a cada visita e não ficam no Moodle. Cada pessoa vê o que já pode ver no Laboratório
- Complemento do Moodle 1.4.0, com a página e o item "Projeto" no menu da trilha

## [1.11.0] - 2026-12-24

### Adicionado
- Avisos imediatos do Moodle: quando uma trilha é criada ou alterada, ou quando mudam nela atividades, conclusões, inscrições, papéis ou grupos, só ela é sincronizada, na hora. A verificação a cada 15 minutos continua
- Trilha da categoria Assembleia gera uma instância do tipo Assembleia, com os inscritos como participantes, ativa entre as datas de início e fim da trilha. O Modo Assembleia começa e termina com ela, e as assembleias já iniciadas podem ser escolhidas como origem das responsabilidades
- Quadro das assembleias: Proposta, Convocação, Pauta, Deliberação, Encaminhamentos e Concluída
- Atividades das trilhas viram tarefas: cada atividade com acompanhamento de conclusão no Moodle é uma tarefa no quadro do projeto, com descrição, datas, link e o andamento de quem está na trilha. A tarefa avança no quadro conforme as conclusões, e as pendentes aparecem no painel de cada pessoa. Dá para desligar por projeto
- O complemento do Moodle cria as categorias Aprendizagem, Pesquisa, Criação e Assembleia, se não existirem
- Complemento do Moodle 1.3.0: informa as atividades e as conclusões, envia os avisos, assinados e sem dados de pessoas, e ganha uma página de configuração para quando o Moodle está em outro servidor

### Corrigido
- Escolher o Modo Assembleia sem haver assembleia em andamento deixava a tela Instâncias em "Carregando...". Agora o modo não muda e a tela explica por quê. O modo exibido também se atualiza com a página aberta
- Participar de uma assembleia dava para sempre o nível de decisão dela. Agora, só enquanto está em andamento
- Quando o Moodle não informava a categoria de uma trilha, a sincronização parava com erro ou trocava o tipo dela. Agora, a trilha continua com o tipo que tinha

## [1.10.0] - 2026-12-24

### Alterado
- Responsabilidades são de instâncias (círculos, núcleos e assembleias). As de um projeto valem nele; as do Projeto do Coletivo, em todo o coletivo. Exerce a responsabilidade quem participa da instância e tem o papel de mesmo nome; as pessoas de um núcleo são também as dos círculos que o formam
- Página de responsabilidades refeita: atribuir, transferir e declinar, com prazo opcional, a assembleia ou a decisão de origem, quem exerce e o histórico
- Ponto de partida: até uma instância assumir, cada responsabilidade fica com quem criou a trilha ou o projeto e, no coletivo, com a administração do site. Se a instância a deixa, volta a essas pessoas. Sem saber quem criou, ou se a pessoa saiu, responde a administração
- O modo descentralizado exige as seis responsabilidades atribuídas, e não só um círculo no coletivo
- Banco de dados 1.7.0: prazo, assembleia e encerramento nas responsabilidades, e quem criou cada projeto. As antigas de pessoas ou de um só projeto são encerradas e ficam no histórico

### Adicionado
- Atribuição de uma responsabilidade ou de todas as que ainda não têm instância, de uma vez
- Complemento do Moodle 1.1.0: informa quem criou cada trilha
- Ação `ql_task_panel_end`, para outros plugins completarem o painel da tarefa

### Corrigido
- Consulta aprovada era registrada como decisão rejeitada

## [1.9.0] - 2026-12-23

### Adicionado
- Horas de trabalho nas tarefas: iniciar, pausar e parar, com um cronômetro por pessoa em cada momento, ou lançamento direto, sempre com a descrição das ações realizadas. Cada pessoa registra as próprias horas; quem cuida do projeto pode corrigir ou excluir as de outras
- Ações da tarefa, em sequência ou não. Conforme o modelo organizativo, não são atribuídas a ninguém: quem faz, marca
- Subtarefas, em um nível, com responsável, prazo, horas e custos próprios. A tarefa principal soma as horas das subtarefas
- Responsável no formulário da tarefa: uma pessoa ou uma instância do projeto
- Tipo de trabalho: voluntário, remunerado indiretamente ou remunerado diretamente pelo projeto. No último, o valor combinado ou por hora gera uma despesa prevista na Gestão Coletiva, separada das outras despesas da tarefa, única, parcelada ou recorrente
- Seções nas abas da suíte, pelo filtro `ql_suite_sections`

### Alterado
- Tarefa com horas registradas não pode ser excluída, só fechada
- Banco de dados 1.5.0: tabelas de horas e de ações

### Corrigido
- "Horas Estimadas" do formulário não era gravado

## [1.8.1] - 2026-12-23

### Corrigido
- Ao arrastar um cartão para outra coluna, a tarefa podia voltar para a coluna e o estado anteriores: a coluna de origem também avisava o servidor
- O estado da tarefa acompanha todas as colunas, e não só a de conclusão: a primeira, "Backlog" e "Para Fazer" deixam a tarefa aberta; "Revisão", "Avaliação" e "Validação", em revisão; as outras, em progresso. "Concluído" conclui e, nos quadros sem ela, a última coluna, como "Publicação"
- Estado "Em Revisão" nos formulários de criar e editar tarefa

## [1.8.0] - 2026-12-23

### Adicionado
- Forma de pagamento do custo da tarefa: único, parcelado ou recorrente sem data para terminar. No recorrente, o custo é o valor esperado de cada pagamento, com estimativa mínima e máxima opcionais. Requer a Gestão Coletiva 2.4.0
- Mudar o custo ou a estimativa de uma despesa recorrente já iniciada vale para os próximos pagamentos; mudar o intervalo começa outra série na data do próximo

### Alterado
- A despesa recorrente continua depois de a tarefa ser concluída. Termina quando a forma de pagamento ou o custo mudam na tarefa, quando é cancelada na Gestão Coletiva ou quando a tarefa é excluída
- O custo real da tarefa soma também os pagamentos seguintes da recorrência
- As parcelas de uma tarefa podem ser vistas e canceladas juntas na Gestão Coletiva

## [1.7.0] - 2026-12-23

### Adicionado
- Data da despesa e parcelamento na tarefa: o custo total é dividido em até 60 parcelas mensais, trimestrais ou anuais, e cada uma vira uma despesa prevista na sua data
- Ao mudar o custo ou as parcelas, as já efetivadas ficam como estão e o restante é redividido. O custo real da tarefa é a soma das efetivadas
- O formulário da tarefa avisa quando "Auto-criar Lançamentos" está desligado

### Alterado
- O custo de uma tarefa vira despesa prevista na Gestão Coletiva assim que ela é criada, na data da despesa ou, sem ela, na data limite da tarefa. Antes, só quando era concluída
- A despesa prevista acompanha título, custo e vencimento da tarefa, não expira enquanto a tarefa existir e é cancelada se o custo for retirado ou a tarefa excluída. Requer a Gestão Coletiva 2.3.0
- "Auto-criar Lançamentos" vem ligado em instalações novas. Quem já salvou a tela de Integrações mantém a escolha
- Mover um cartão para a coluna "Concluída" ou "Concluído" conclui a tarefa; tirá-lo de lá a reabre

## [1.6.1] - 2026-12-23

### Corrigido
- A tela de criar ou editar território dava erro crítico quando havia alguma instância, e o mapa não carregava
- `[ql_territory_map territory_id="…"]` mostra o território, com marcador, área e endereço. Antes mostrava só o mapa do Brasil
- `[ql_territory_map]` funciona também em posts, e `[ql_user_location_selector]`, em páginas públicas
- Erro de JavaScript em todas as telas do Laboratório

### Segurança
- Os dados de um território para o mapa respeitam a visibilidade: "Apenas Membros" exige entrar no site; privados e rascunhos, permissão de edição

## [1.6.0] - 2026-12-23

### Adicionado
- Menu único **Organização** para a suíte: Laboratório, Gestão Coletiva e Envolvimento. As telas de cada plugin ficam em abas no alto da página, com os mesmos endereços e permissões. Sem o Laboratório ativo, os outros dois voltam a ter menus próprios
- O Painel da Organização é o primeiro item do menu e tem atalhos para os três plugins
- A janela "Gerenciar papéis" funciona: papéis globais e de cada projeto, com prazo, inclusão e retirada
- Filtro "Meus projetos" na lista de projetos do administrador

### Alterado
- A gestão de papéis fica só em Organização, nas abas "Por pessoa" e "Por projeto". O endereço antigo do Laboratório redireciona para lá
- Com o envio ao Moodle desligado, os papéis vindos do Moodle e os papéis globais aparecem travados. Antes, um papel retirado no WordPress voltava na sincronização seguinte

### Corrigido
- O Painel e "meus projetos" contavam só os projetos de que a pessoa era dona. Agora mostram todos de que ela participa, com os papéis
- A lista de projetos do administrador parava em 20
- Links do painel que levavam a uma página inexistente

### Segurança
- A tela de papéis mostrava nomes e e-mails de todos a qualquer conta cadastrada. Agora só administradores veem os e-mails, e Guias veem apenas as pessoas dos próprios projetos

## [1.5.1] - 2026-12-23

### Corrigido
- A imagem da trilha não era importada quando o Moodle tem `slasharguments` desligado, e o projeto ficava com o logotipo do site
- O laboratório e as listas de projetos mostram todos os projetos. Antes paravam em 10 ou 12. `limite="10"` no shortcode continua limitando

## [1.5.0] - 2026-12-23

### Adicionado
- Seção Gestão Coletiva na página do projeto, com painel, lançamentos e livro-caixa do fundo. Só aparece com o plugin Gestão Coletiva ativo e o fundo ligado ao projeto. `mostrar_gestao="nao"` em `[ql_projeto]` a esconde
- Papéis que o Moodle já tem com outro nome técnico são reconhecidos e não são criados de novo: `manager`, `teacher`, `operator`, `communicator` e `documenting`, quando se chamam Gestão, Orientação, Operação, Comunicação e Documentação. O Gerente comum continua de fora
- Conta ativa do WordPress sem nome ou sobrenome é ligada ao Moodle pelo e-mail, e o que falta é copiado de lá. Em cadastro aberto ao público não
- O formulário do projeto mostra o limite para doações anônimas e, quando o limite é por projeto, permite alterá-lo
- Tarefas têm custo. Com a opção "Auto-criar Lançamentos", a tarefa concluída vira despesa prevista no fundo, lançada por quem tem papel para isso e efetivada por outra pessoa
- Permissões por escopo (`QL_Scope`): os papéis do projeto decidem o que cada pessoa pode no fundo correspondente da Gestão Coletiva, sem gravar permissão na conta. Orientação, Documentação e Gestão lançam despesas e administram; Gestão efetiva. Papel global vale também no fundo do coletivo e, nos demais, por um círculo ou núcleo responsável
- Cada projeto tem um fundo na Gestão Coletiva, criado e atualizado pelo Laboratório. Projeto em formação ou inativo deixa o fundo em rascunho
- O sincronizador antigo que criava projetos a partir dos fundos foi desligado: duplicava os projetos
- Quadro "Pessoas e papéis" em cada projeto, no painel e na página do projeto, com os 7 papéis do Modelo Organizativo. Os papéis se somam e podem ter prazo
- A página inicial do Moodle (curso 1) é a trilha do Projeto do Coletivo: os papéis dados nela valem só nesse projeto e no fundo dele, nos dois sentidos, como nas outras trilhas. A atribuição global é outra coisa: determina os papéis globais do WordPress, que valem também no Projeto do Coletivo. Dar um papel global no WordPress é atribuí-lo no Moodle, e só vale se ele aceitar. Toda pessoa cadastrada é participante
- Cada projeto com trilha tem uma categoria de posts, e quem está inscrito na trilha é autor nela: escreve, publica e edita os próprios posts só nessa categoria. A página do projeto mostra as publicações
- Guias atribuem papéis no próprio projeto; Orientação, Documentação e Gestão exigem um administrador
- Ao ser ativado ou atualizado, o plugin instala o complemento em um Moodle do mesmo servidor e prepara serviço, funções e token. Funciona com o Moodle configurado como `mysqli` ou `mariadb`
- O complemento do Moodle (pasta `moodle/`) cria os papéis da lista que faltarem, sem mudar nome ou permissões dos existentes
- Sincronização de usuários, inscrições e papéis das trilhas nos dois sentidos entre WordPress e Moodle. Se os dois lados mudarem, vale o Moodle
- O envio ao Moodle vem desligado: a página do Moodle mostra o que seria enviado antes de ligar
- Pessoa criada no WordPress é ligada à do Moodle com o mesmo e-mail, nome e sobrenome, ou criada lá; enquanto não houver vínculo, a conta fica inativa
- Quem é retirado de um projeto tem a inscrição suspensa no Moodle, e quem é excluído do WordPress tem a conta suspensa: notas e histórico são mantidos
- A lista de usuários mostra a situação de cada conta no Moodle
- Os 7 papéis aparecem entre os papéis do WordPress: Participante com as permissões de Assinante e os demais, de Autor

### Alterado
- Papel em um projeto dá permissão só nele; no site valem os papéis globais
- Guia corresponde a professor com edição no Moodle; professor sem edição também é reconhecido como Guia
- No Projeto do Coletivo, a permissão vem dos papéis no projeto, e não mais da função no WordPress
- Conta suspensa no Moodle fica inativa no WordPress
- Papel alterado no WordPress não impede mais que a pessoa saia do projeto ao deixar a trilha
- Papéis dados ou retirados no WordPress só vão para o Moodle com o envio ligado
- Administradores do WordPress nunca ficam inativos nem têm os dados sincronizados

### Removido
- Tudo que criava ou alterava projetos a partir dos fundos da Gestão Coletiva, e a opção "Habilitar Integração GC", que não tinha efeito
- Rota REST que copiava dados do fundo para o projeto (`gc-sync/project`): quem manda é o projeto
- O Kanboard não faz mais parte do ecossistema: saem a migração, as permissões, o login e as configurações dele. As colunas `kanboard_*` deixam de ser criadas; onde já existem, ficam sem uso

### Corrigido
- O fundo de um projeto excluído continuava recebendo contribuições: agora é arquivado, com lançamentos e saldo mantidos
- Trocar o projeto do coletivo ajusta os fundos na hora e não cria mais um fundo sem projeto. O fundo que o novo projeto do coletivo tinha é arquivado, e volta se ele deixar de ser o do coletivo
- O Projeto do Coletivo tem uma só definição, usada em todo o plugin
- Pessoa com mais de um papel no WordPress fica com as permissões do mais alto, e não do último
- O plugin não grava mais direto no banco de dados do Moodle
- Excluir um usuário retira também o vínculo com o Moodle, os papéis e as participações em projetos e círculos

## [1.4.0] - 2026-12-22

### Alterado
- O círculo de um grupo excluído no Moodle é arquivado: sai das listas e das contagens, mas mantém membros e histórico. Se o grupo voltar a aparecer, o círculo é restaurado
- Cada projeto público tem uma única página, em `lab/projeto/<projeto>/`; os endereços antigos redirecionam
- Projetos inativos ou em formação não aparecem para visitantes, nem os nomes das pessoas na linha do tempo
- Inscrições e papéis das trilhas são sincronizados com os projetos a cada 15 minutos
- Quem deixa a trilha sai do projeto, exceto o dono, quem entrou por outro caminho e quem teve o papel alterado no WordPress
- Papéis de Orientação, Documentação e Gestão vindos do Moodle só entram quando um administrador sincroniza
- Guias gerenciam apenas os círculos dos seus projetos

### Corrigido
- A imagem da trilha do Moodle aparece na página do projeto e no laboratório, e acompanha trocas feitas no Moodle
- Editar um projeto não apaga mais a sua página pública
- A sincronização não altera mais a data de criação do projeto
- O token do Moodle não é mais gravado no log nem no banco ao importar imagens
- A leitura de inscritos e papéis do Moodle, que falhava com "Invalid parameter value"
- Importar um papel não o envia de volta ao Moodle, e retirá-lo no WordPress não cancela mais a inscrição no curso
- Professores e gestores da trilha recebem permissão de editar o projeto
- Salvar o perfil não apaga mais as permissões dos papéis

## [1.3.0] - 2026-12-22

### Adicionado
- Cada grupo criado em uma trilha do Moodle vira um círculo do projeto, com os membros sincronizados a cada 15 minutos

### Corrigido
- Projeto com vários círculos ativa com qualquer círculo completo e só fica inativo quando não resta nenhum

## [1.2.0] - 2026-12-22

### Segurança
- Login por SSO desativado e sessões antigas invalidadas
- Permissão exigida em todas as ações AJAX; votos validados; localização exata só para a própria pessoa e administradores

### Banco de dados
- Esquema único em `QL_Database::get_schema()`, com migração automática para a versão 1.1.0 (**faça backup antes de atualizar**)
- Tabelas criadas só na instalação ou atualização, pelo hook `ql_install_tables`

### Corrigido
- Limpeza de exemplos só apaga tarefas `DEMO-nnn`
- Ativação de projetos, exclusão e busca de tarefas, modo assembleia e grafo de governança

### Desempenho
- Fim das alterações de tabela, regravação de usuários e chamada ao Moodle a cada visita
- Scripts do admin só nas páginas do plugin; `vis-network` fixado na versão 9.1.6

### Removido
- `assets/js/deprecated/`, `test-final-modals.js` e `class-ql-task.php.backup`

## [1.1.1-production] - 2025-10-27

### 📚 Documentação
- **README.md Atualizado**: Documentação completamente revisada com novas funcionalidades
- **Versioning Corrigido**: Alinhamento entre README e CHANGELOG para versão atual
- **Changelog Expandido**: Histórico completo de implementações e correções

### 🎯 Funcionalidades Documentadas
- **Sistema de Modais**: Documentação detalhada do event delegation robusto
- **Interface Aprimorada**: Especificações técnicas dos botões circulares e responsividade
- **Correções Críticas**: Documentação das resoluções de problemas de modal reabertura
- **Performance**: Detalhamento das otimizações implementadas

### 🔧 Preparação para Pull Request
- **Documentação Completa**: Todos os arquivos README e CHANGELOG atualizados
- **Transparência**: Informações claras sobre uso de IA como ferramenta
- **Histórico Detalhado**: Changelog completo para submissão aos autores originais

## [1.1.0-beta-stable] - 2025-10-03

### ✨ Adicionado
- **Sistema de Modais Robusto**: Implementado sistema final de modais com event delegation robusto
- **Botão Adicionar Aprimorado**: Design circular minimalista com símbolo "+" centralizado  
- **Botões de Edição nos Cards**: Cada card agora possui um botão específico para edição (✏️)
- **Auto-recuperação de Eventos**: Sistema monitora e religa eventos automaticamente se necessário
- **Monitoramento Automático**: Verificação periódica da integridade dos eventos (a cada 5 segundos)

### 🎨 Melhorado
- **Design Circular**: Botão "Adicionar tarefa" reformulado com design circular elegante
- **Estados Interativos**: Hover, focus e active states com animações suaves e feedback visual
- **Responsividade**: Ajustes automáticos para diferentes tamanhos de tela (40px → 36px em mobile)
- **Acessibilidade**: Outline adequado para navegação por teclado e estados focados
- **Performance**: Event delegation no body evita problemas com DOM dinâmico

### 🔧 Corrigido
- **Modal Reabertura**: Corrigido problema crítico onde modais só abriam uma vez
- **Conflitos de Scripts**: Resolvidos conflitos entre `task-modals.js` e sistema final
- **Interceptação de Eventos**: Melhorada captura robusta de cliques em botões e cards
- **Refresh do Board**: Eventos mantidos após atualização do quadro Kanban
- **DOM Dinâmico**: Sistema resistente a recriação de elementos

### 🧹 Removido
- **Arquivos de Debug**: Movidos para pasta `assets/js/deprecated/`
  - `debug-modal-system.js` - Sistema de debug
  - `fix-kanban-clicks.js` - Correções antigas de cliques
  - `force-modal-display.js` - Sistema de força bruta de modais
  - `functional-modals.js` - Versão funcional anterior
  - `simple-working-modals.js` - Sistema simples de modais
  - `ultimate-click-fix.js` - Correções definitivas antigas
- **Scripts Conflitantes**: Desabilitado carregamento do `task-modals.js`
- **Logs Excessivos**: Reduzidos logs de debug na versão de produção

### 🎯 Status Funcional
- ✅ Criação de tarefas funcionando perfeitamente via botão circular "+"
- ✅ Edição de tarefas via botões nos cards (✏️) 
- ✅ Modais abrem consistentemente sem necessidade de reload da página
- ✅ Design responsivo e acessível em todas as resoluções
- ✅ Performance otimizada com event delegation robusto

## [1.0.3-production] - 2025-09-23

### ✨ Adicionado
- Sistema de auto-correção de problemas conhecidos
- Limpeza automática de cache problemático na inicialização
- Verificação contínua de capabilities para administradores
- CSS separado para cards de projetos (`assets/css/project-cards.css`)
- Logs detalhados para monitoramento de operações

### 🎨 Melhorado
- **Interface dos Cards de Projetos:**
  - Altura padronizada de 350px para todos os cards
  - Remoção automática de HTML das descrições usando `wp_strip_all_tags()`
  - Truncamento inteligente de texto longo (120 caracteres) com "..."
  - Layout flexbox com distribuição consistente de conteúdo
  - Hover effects sutis com sombra
  - Design responsivo melhorado para mobile

- **Sistema de Permissões:**
  - Configuração automática completa de capabilities na ativação
  - Lista expandida de permissões necessárias
  - Verificação e correção automática de capabilities ausentes
  - Suporte aprimorado para diferentes níveis de usuário

### 🔧 Corrigido
- **Problemas de Exibição:**
  - Projetos não aparecendo por falta de capability `view_all_projects`
  - Status de projetos NULL/vazio sendo corrigido automaticamente para 'active'
  - HTML renderizado incorretamente nos resumos dos cards
  - Tamanhos inconsistentes de cards dependendo do conteúdo

- **Performance:**
  - Cache desatualizado interferindo na listagem de projetos
  - Transients problemáticos sendo removidos automaticamente
  - Object cache sendo limpo quando necessário

### 🧹 Removido
- Scripts de correção desnecessários que não são mais necessários:
  - `correcao-permissoes-usuario.php`
  - `correcao-pagina-projetos.php` 
  - `correcao-cards-projetos.php`
  - `diagnostico-sistema-completo.php`
  - `diagnostico-projetos-especifico.php`
  - `debug-interface-projetos.php`

### 📚 Documentação
- README.md completamente reescrito e atualizado
- Seção "Solução de Problemas" com problemas resolvidos automaticamente
- Documentação de logs e monitoramento
- Changelog criado para versionamento adequado

### 🔒 Segurança
- Sanitização rigorosa de dados de entrada
- Verificações de permissão aprimoradas
- Validação de integridade de banco contínua

## [1.0.2-production] - 2025-09-22

### 🔧 Corrigido
- Integração estabilizada com Plugin Gestão Coletiva
- Sistema de sincronização melhorado
- Correções de bugs menores na interface

### ⚡ Melhorado
- Performance geral do plugin
- Compatibilidade com versões mais recentes do WordPress

## [1.0.0-beta] - 2025-09-15

### ✨ Inicial
- Lançamento inicial do plugin
- Funcionalidades básicas de gestão de projetos
- Integração com Plugin Gestão Coletiva
- Sistema básico de quadros Kanban
- Interface administrativa fundamental

### 📋 Funcionalidades
- Criação e gestão de projetos
- Sistema básico de permissões
- Integração com Moodle através do GC
- Dashboard administrativo simples

---

## Legenda dos Tipos de Mudança

- ✨ **Adicionado** - Para novas funcionalidades
- 🎨 **Melhorado** - Para mudanças em funcionalidades existentes  
- 🔧 **Corrigido** - Para correções de bugs
- 🧹 **Removido** - Para funcionalidades removidas
- 📚 **Documentação** - Para mudanças na documentação
- 🔒 **Segurança** - Para correções de vulnerabilidades
- ⚡ **Performance** - Para melhorias de performance
- 🔄 **Alterado** - Para mudanças em funcionalidades existentes

---

**Padrão de Versionamento:**
- **MAJOR.MINOR.PATCH-STAGE**
- **MAJOR**: Mudanças incompatíveis na API
- **MINOR**: Funcionalidades adicionadas de forma compatível
- **PATCH**: Correções de bugs compatíveis
- **STAGE**: beta, rc, production