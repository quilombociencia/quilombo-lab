# Complemento do Quilombo Lab para o Moodle

Requer Moodle 4.2 ou mais novo. O plugin do WordPress o instala sozinho quando os dois estão no mesmo servidor e o
servidor web pode gravar na pasta `local/` do Moodle. O resultado aparece em Quilombo Lab > Moodle.

O que ele faz no Moodle:

- liga os serviços web e o protocolo REST;
- acrescenta as funções necessárias ao serviço do token já usado pelo WordPress ou, se não houver, cria o serviço
  "Quilombo Lab" e um token da administração limitado a essas funções;
- cria as categorias Aprendizagem, Pesquisa, Criação e Assembleia, se não existirem com esses nomes ou como
  "Trilhas de ...", em qualquer nível. As existentes não mudam;
- quando pedido no WordPress, cria os papéis Orientação, Operação, Comunicação, Documentação e Gestão que faltarem.
  Os papéis valem em cada trilha e no Moodle inteiro (papéis do coletivo). O papel Professor (Guia) passa a poder ser
  atribuído também no Moodle inteiro; nome e permissões dos papéis existentes não mudam.
- mostra esses papéis nos perfis: acrescenta-os a Administração do site > Usuários > Permissões > Políticas de usuário >
  Papéis visíveis em perfis e às permissões para ver papéis, e lista no perfil completo os do coletivo e os de cada trilha;
- informa ao WordPress quem criou cada trilha, pelo registro de atividades do Moodle. É essa pessoa que responde
  inicialmente pelo projeto;
- avisa o WordPress na hora quando uma trilha é criada, alterada ou excluída ou quando inscrições, papéis ou grupos mudam. O aviso leva só os números das trilhas, assinados;
- confirma ao WordPress quais trilhas foram excluídas, para que os projetos delas sejam arquivados;
- mostra em cada trilha a página "Projeto", só para consulta, com os dados pedidos ao WordPress na hora. O pedido leva o
  número da trilha e o da pessoa, assinados, e a resposta não fica guardada;
- entrega como notificações do Moodle os avisos de tarefas, finanças e participação do WordPress. Cada pessoa escolhe como
  receber cada tipo em Preferências > Preferências de notificação;
- quando o envio de alterações está ligado no WordPress, cria em cada trilha a atividade Pasta "Documentação do projeto",
  que é o repositório de documentos. O papel Documentação pode mudar os arquivos dessa pasta, e só dela. Os arquivos
  aparecem na página do projeto no WordPress e são abertos por endereços assinados, válidos por poucos minutos. Uma
  pasta oculta ou com restrição de acesso deixa de aparecer lá. A descrição da pasta é a mesma nos dois lados;
- cria as trilhas dos pedidos aprovados em Laboratório > Documentação: ocultas, na categoria do tipo e com quem pediu como
  guia. O número de identificação do curso guarda a chave do pedido e não deve ser mudado antes de o projeto aparecer no
  Laboratório;
- com o bloco `blocks/quilombolab`, mostra "Minhas tarefas" no Painel. O servidor web precisa poder gravar também na
  pasta `blocks/` do Moodle. Quem já personalizou o próprio Painel acrescenta o bloco por lá;
- a partir do Moodle 4.4, põe o campo "Tipo da trilha" no formulário da trilha. O tipo é a categoria: nada mais é
  guardado.

## Instalação manual

Funciona com `$CFG->dbtype` `mysqli` ou `mariadb`.

1. Copie `local/quilombolab` para a pasta `local/` do Moodle, `blocks/quilombolab` para a pasta `blocks/` e, com o usuário do servidor web, rode
   `php local/quilombolab/cli/install.php`. O painel do Moodle também serve, mas recusa MariaDB configurado como `mysqli`.
2. Crie um token para o serviço "Quilombo Lab" e informe-o no WordPress, em Quilombo Lab > Configurações.
3. Para os avisos imediatos, copie o endereço e a chave que aparecem na página do Moodle no WordPress para
   Administração do site > Plugins > Plugins locais > Quilombo Lab, no Moodle.
