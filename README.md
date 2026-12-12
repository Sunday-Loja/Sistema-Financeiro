# Sistema Financeiro — Sunday Acessórios

Repositório dedicado ao desenvolvimento, documentação e versionamento do **Sistema de Controle e Acerto Financeiro** da Sunday Acessórios (Snippet `#103` no WordPress/WooCommerce).

---

## Visão Geral

O módulo implementa um sistema completo de **contas a receber, caixa de balcão e auditoria financeira** integrado ao painel administrativo do WordPress/WooCommerce, com suporte nativo a **HPOS (High-Performance Order Storage)**, atualização dupla de metadados (*dual-write*) e fluxo **PRG (Post/Redirect/Get)** para evitar envios duplicados.

- **Arquivo principal:** [`snippet-103-controle-financeiro.php`](./snippet-103-controle-financeiro.php) (`5.686` linhas, escopo `admin`)
- **Snippet no WordPress:** `https://sundayacessorios.com.br/wp-admin/admin.php?page=edit-snippet&id=103`
- **Repositório:** `https://github.com/Sunday-Loja/Sistema-Financeiro`

---

## Módulos e Funcionalidades

### 1. Painel e Listagem Financeira (`financeiro-loja`)
- **Filtros inteligentes de período:** *Hoje*, *7 dias*, *30 dias*, *Mês* e *Personalizado*.
- **Filtros operacionais:** visão *Antes do Acerto* (pendentes), *Depois do Acerto* (concluídos/quitados) e *Todos*, além de busca numérica/textual otimizada.
- **KPIs e Analytics:** cartões de indicadores financeiros em grid responsivo e agregações segmentadas por loja/área.

### 2. Acerto Financeiro (`financeiro-loja-acerto`)
- **Baixa unitária ou em lote:** conferência e quitação de um ou vários pedidos simultaneamente.
- **Múltiplos pagamentos:** combinação de diferentes formas no mesmo acerto (ex.: Pix, Cartão, Dinheiro, Depósito com instituição financeira), com suporte a pagamento parcial (`pago-aguardando-r`) ou quitação total (`completed`).
- **Desconto em lote (rateio pro-rata):** aplicação de desconto distribuído proporcionalmente entre múltiplos pedidos, restrito a pedidos do **mesmo cliente**, com validação de teto de desconto no front-end (JS) e back-end (PHP).
- **Devoluções e cancelamento no balcão:** registro de devolução parcial de itens ou cancelamento total do pedido (`cancelado-loja`).
- **Comprovantes privados:** upload e visualização autenticada de comprovantes/extratos (`sunday_ver_comprovante`) com isolamento por loja e proteção contra acesso cruzado.
- **Edição auditada de cliente manual:** alteração de nome do cliente manual diretamente no financeiro com registro de auditoria e *dual-write* HPOS.
- **Integração Bling e WooCommerce:** geração automática do resumo de pagamento para o Bling e exibição do resumo financeiro dentro da tela administrativa do pedido.

### 3. Venda Direta da Loja (`financeiro-loja-venda-direta`)
- Lançamento ágil de vendas diretas/balcão com busca de produtos via AJAX (`sunday_buscar_produto_troca`).
- Atalhos de preenchimento rápido (`= Saldo`), múltiplos meios de pagamento, desconto validado e anexo de comprovantes.

### 4. Retificação / Correção de Pagamento (`financeiro-loja-retificar`)
- Correção de pagamentos em pedidos com status `completed` ou `pago-aguardando-r`.
- **Fechamento mensal:** lojistas podem retificar apenas pedidos do mês atual; períodos anteriores exigem perfil de Gerência/Administração.
- **Reabertura controlada:** apenas Administrador/Dono pode zerar pagamento na retificação e reabrir o pedido como *Pedido pronto*.

### 5. Exportação e Relatórios
- **Excel (`.csv`):** exportação compatível com Excel PT-BR (`sunday_export=csv`), respeitando os filtros ativos.
- **PDF / Impressão:** geração de relatório formatado para impressão/PDF (`sunday_export=pdf`).

---

## Segurança, Permissões e Segregação de Funções

O sistema aplica controle de acesso baseado em papéis (*roles*), integrado às travas anti-fraude do **Snippet `#131`**:

| Perfil (`role`) | Escopo de Visão | Operações Permitidas |
| :--- | :--- | :--- |
| `administrator`, `dono`, `shop_manager` | **Global** (todas as lojas) | Listagem, Acerto, Venda Direta, Retificação (inclusive meses anteriores), zerar pagamentos e conferência de estoque |
| `lojista` | **Restrito à área** (`L1` ou `L3`) | Listagem, Acerto, Venda Direta e Retificação apenas do mês atual e da própria loja |
| `estoque` | **Global** (operacional) | Visualização e confirmação de retorno físico de peças devolvidas ao estoque (`confirmar_retorno_estoque`), com restauração automática de estoque no cancelamento; **bloqueado** para baixas financeiras, vendas diretas e retificações |

---

## Estrutura do Repositório

```text
Sistema-Financeiro/
├── README.md                              # Documentação do sistema e escopo funcional
└── snippet-103-controle-financeiro.php    # Código-fonte completo do Snippet #103
```
