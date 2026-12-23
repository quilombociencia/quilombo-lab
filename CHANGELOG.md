# Changelog - Quilombo Laboratório de Projetos

Todas as mudanças notáveis neste projeto serão documentadas neste arquivo.

O formato é baseado em [Keep a Changelog](https://keepachangelog.com/pt-BR/1.0.0/),
e este projeto adere ao [Semantic Versioning](https://semver.org/lang/pt-BR/spec/v2.0.0.html).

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